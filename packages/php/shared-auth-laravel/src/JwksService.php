<?php

namespace Maya\Auth;

use Maya\Auth\Contracts\JwksServiceInterface;
use Maya\Auth\Exceptions\InvalidTokenException;
use Maya\Auth\Exceptions\JwksUnavailableException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Math\BigInteger;
use RuntimeException;

class JwksService implements JwksServiceInterface
{
    private const CACHE_KEY = 'jwks_keys';

    /** Última respuesta buena de Keycloak, para cuando no se puede pedir otra. */
    private const RESERVE_KEY = 'jwks_keys:reserve';

    private const RESERVE_TTL = 86400;

    /**
     * Mientras exista no se pide el JWKS: el `kid` llega sin autenticar y cada uno desconocido
     * provocaría una petición a Keycloak. Son segundos para que una rotación se note enseguida.
     */
    private const PAUSE_KEY = 'jwks_keys:pause';

    private const PAUSE_TTL = 5;

    private const LOCK_KEY = 'jwks_keys:lock';

    private const HTTP_TIMEOUT = 5;

    /** Keycloak usa el SHA-256 de la clave en base64url. */
    private const KID_PATTERN = '/^[A-Za-z0-9_-]{1,255}$/D';

    private function cacheTtl(): int
    {
        return (int) config('auth.jwks_cache_ttl', 3600);
    }

    /**
     * Removes the cached JWKS (and the reserve copy) so the next call to getPublicKey()
     * re-fetches from Keycloak. Use this after a key rotation event.
     */
    public function invalidateCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::RESERVE_KEY);
        Cache::forget(self::PAUSE_KEY);
    }

    /**
     * Devuelve la clave pública RSA correspondiente al kid del token.
     *
     * Primero busca en la caché; si no está, pide el JWKS a Keycloak. Si Keycloak no responde,
     * vale la última respuesta buena, como mucho durante 24 horas.
     */
    public function getPublicKey(string $kid): string
    {
        if (preg_match(self::KID_PATTERN, $kid) !== 1) {
            throw new InvalidTokenException('JWT kid header is not valid');
        }

        $keys = Cache::get(self::CACHE_KEY) ?? $this->refreshedKeys($kid);

        if (! isset($keys[$kid])) {
            $keys = $this->refreshedKeys($kid, unknownKid: true);
        }

        return $keys[$kid] ?? throw new InvalidTokenException('JWKS key not found for the token kid');
    }

    /**
     * @return array<string, string> kid → PEM
     *
     * @throws JwksUnavailableException si no hay respuesta de Keycloak y la reserva no tiene el kid
     */
    private function refreshedKeys(string $kid, bool $unknownKid = false): array
    {
        if (! Cache::has(self::PAUSE_KEY)) {
            $this->refresh($kid, $unknownKid);
        }

        $keys = Cache::get(self::RESERVE_KEY) ?? [];

        if (! isset($keys[$kid]) && Cache::get(self::PAUSE_KEY) === 'failed') {
            throw new JwksUnavailableException('JWKS key not found for the token kid (last JWKS request failed)');
        }

        return $keys;
    }

    /**
     * Pide el JWKS de una en una: tras una rotación llegan muchas peticiones a la vez con el kid
     * nuevo. Las demás esperan el resultado, salvo que la reserva ya tenga su clave.
     */
    private function refresh(string $kid, bool $unknownKid): void
    {
        $lock = Cache::lock(self::LOCK_KEY, 2 * self::HTTP_TIMEOUT)->betweenBlockedAttemptsSleepFor(50);

        if (! $lock->get()) {
            if (isset(Cache::get(self::RESERVE_KEY)[$kid])) {
                return;
            }

            try {
                $lock->block(self::HTTP_TIMEOUT + 1);
            } catch (LockTimeoutException $e) {
                throw new JwksUnavailableException('Timed out waiting for the JWKS', previous: $e);
            }
        }

        try {
            $keys = Cache::get(self::CACHE_KEY);
            $needed = $unknownKid ? ! isset($keys[$kid]) : $keys === null;

            if ($needed && ! Cache::has(self::PAUSE_KEY)) {
                $this->fetchAndCacheKeys($unknownKid);
            }
        } finally {
            $lock->release();
        }
    }

    private function fetchAndCacheKeys(bool $unknownKid): void
    {
        $jwksUrl = config('auth.jwks_url');

        try {
            $response = Http::timeout(self::HTTP_TIMEOUT)->get($jwksUrl);

            if (! $response->successful()) {
                throw new RuntimeException("JWKS endpoint returned {$response->status()}");
            }

            $jwks = $response->json()['keys'] ?? null;

            if (! is_array($jwks)) {
                throw new RuntimeException('JWKS endpoint returned no key list');
            }
        } catch (\Throwable $e) {
            Log::warning('JWKS fetch failed, using cached keys (Zero Trust fallback)', [
                'error' => $e->getMessage(),
                'url'   => $jwksUrl,
            ]);
            Cache::put(self::PAUSE_KEY, 'failed', self::PAUSE_TTL);

            return;
        }

        $keys = $this->parseJwks($jwks);

        if ($keys === []) {
            // Keycloak ha respondido que no hay claves: las anteriores tampoco valen ya.
            Log::error('JWKS has no usable RS256 signing keys', ['url' => $jwksUrl]);
            $this->invalidateCache();
            Cache::put(self::PAUSE_KEY, 'failed', self::PAUSE_TTL);

            return;
        }

        Cache::put(self::CACHE_KEY, $keys, $this->cacheTtl());
        Cache::put(self::RESERVE_KEY, $keys, self::RESERVE_TTL);

        if ($unknownKid) {
            Cache::put(self::PAUSE_KEY, 'done', self::PAUSE_TTL);
        }
    }

    /**
     * Convierte las claves del JWKS en un mapa kid → PEM. Una clave que no se puede usar no
     * impide usar las demás.
     *
     * @param  array<mixed>  $jwks
     * @return array<string, string>
     */
    private function parseJwks(array $jwks): array
    {
        $keys = [];

        foreach ($jwks as $key) {
            if (! is_array($key) || ($key['kty'] ?? '') !== 'RSA' || ($key['use'] ?? '') !== 'sig') {
                continue;
            }

            if (isset($key['alg']) && $key['alg'] !== 'RS256') {
                continue;
            }

            $kid = $key['kid'] ?? null;
            $pem = is_string($kid) && preg_match(self::KID_PATTERN, $kid) === 1 ? $this->rsaJwkToPem($key) : null;

            if ($pem === null) {
                Log::warning('JWKS signing key skipped: missing or invalid kid, or unreadable key', ['kid' => $kid]);

                continue;
            }

            $keys[$kid] = $pem;
        }

        return $keys;
    }

    private function rsaJwkToPem(array $jwk): ?string
    {
        if (empty($jwk['n']) || empty($jwk['e'])) {
            return null;
        }

        try {
            $key = PublicKeyLoader::load([
                'n' => new BigInteger($this->base64UrlDecode($jwk['n']), 256),
                'e' => new BigInteger($this->base64UrlDecode($jwk['e']), 256),
            ]);

            // phpseclib3 emits CRLF without trailing newline; normalize to LF + trailing newline
            $pem = str_replace("\r\n", "\n", $key->toString('PKCS8'));

            return str_ends_with($pem, "\n") ? $pem : $pem . "\n";
        } catch (\Throwable) {
            return null;
        }
    }

    private function base64UrlDecode(string $data): string
    {
        $padded = str_pad(strtr($data, '-_', '+/'), strlen($data) + (4 - strlen($data) % 4) % 4, '=');

        return base64_decode($padded);
    }
}
