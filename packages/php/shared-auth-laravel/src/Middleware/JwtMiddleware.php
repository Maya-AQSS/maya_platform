<?php

namespace Maya\Auth\Middleware;

use Maya\Auth\Contracts\JwksServiceInterface;
use Maya\Auth\Exceptions\ExpiredTokenException;
use Maya\Auth\Exceptions\InvalidTokenException;
use Maya\Auth\Exceptions\JwksUnavailableException;
use Maya\Auth\Http\AuthErrorResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

class JwtMiddleware
{
    /** Claim `typ` de los tokens de acceso de Keycloak. */
    private const ACCESS_TOKEN_TYPE = 'Bearer';

    public function __construct(
        private readonly JwksServiceInterface $jwksService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Evita reutilizar un usuario resuelto en una request previa (tests multi-actor).
        Auth::forgetGuards();

        $token = $this->extractToken($request);

        if ($token === null) {
            if (app()->environment('local') && config('auth.dev_bypass_auth', false)) {
                $this->setCurrentUser($request, [
                    'sub' => '00000000-0000-0000-0000-000000000001',
                    'email' => 'dev@maya.localhost',
                    'name' => 'Dev User',
                    'realm_access' => ['roles' => ['super-admin', 'admin', 'user']],
                ]);
                return $next($request);
            }

            $this->logAuthFailure($request, 'Missing Authorization header', isExpected: true);
            return AuthErrorResponse::missingToken();
        }

        // Configuration guard — fail loudly before processing any token in non-testing environments
        if (! app()->environment('testing')) {
            $this->assertConfigured('auth.jwt_audience', 'AUTH_JWT_AUDIENCE');
            $this->assertConfigured('auth.jwt_issuer', 'JWT_ISSUER');
            $this->assertConfigured('auth.jwks_url', 'JWKS_URL');
        }

        try {
            $claims = $this->validateAndExtractClaims($token);
            $this->setCurrentUser($request, $claims);
        } catch (ExpiredTokenException $e) {
            $this->logAuthFailure($request, $e->getMessage(), isExpected: true, errorCode: 'JWT-EXPIRED');
            return AuthErrorResponse::unauthenticated();
        } catch (InvalidTokenException $e) {
            $this->logAuthFailure($request, $e->getMessage());
            return AuthErrorResponse::unauthenticated();
        } catch (\Throwable $e) {
            // Avería, no token malo: con un 401 el frontend cerraría la sesión de todos.
            if (! $e instanceof JwksUnavailableException || $this->isFirstInAMinute('jwks')) {
                report($e);
            }
            return AuthErrorResponse::unavailable();
        }

        return $next($request);
    }

    private function assertConfigured(string $key, string $envName): void
    {
        $value = config($key);

        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("{$envName} is not configured");
        }
    }

    /**
     * El canal `rabbit` (filtro >= warning) lleva los avisos al registro central, y cualquiera puede
     * provocar uno sin tener cuenta: los fallos esperados (sin token, o caducado tras un
     * refetchOnWindowFocus) y los repetidos se quedan en `info`, en el log de la app.
     */
    private function logAuthFailure(
        Request $request,
        string $reason,
        bool $isExpected = false,
        string $errorCode = 'JWT-INVALID',
    ): void {
        $level = $isExpected || ! $this->isFirstInAMinute("{$request->ip()}|{$reason}") ? 'info' : 'warning';

        Log::log($level, 'JWT authentication failed', [
            'ip'         => $request->ip(),
            'user_agent' => $request->userAgent(),
            'reason'     => $reason,
            'error_code' => $errorCode,
        ]);
    }

    private function isFirstInAMinute(string $failure): bool
    {
        $key = 'jwt_failure:'.sha1($failure);

        try {
            return Cache::add($key, 1, 60);
        } catch (\Throwable) {
            // Sin la caché común, el límite pasa a los ficheros de este pod.
            return rescue(fn (): bool => Cache::store('file')->add($key, 1, 60), true, false);
        }
    }

    private function extractToken(Request $request): ?string
    {
        $header = $request->header('Authorization', '');

        if (! str_starts_with($header, 'Bearer ')) {
            return null;
        }

        return substr($header, 7);
    }

    private function validateAndExtractClaims(#[SensitiveParameter] string $rawToken): array
    {
        // Extraer kid del header sin validar aún (necesitamos la clave primero)
        $parts = explode('.', $rawToken);

        if (count($parts) !== 3) {
            throw new InvalidTokenException('Malformed JWT');
        }

        $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        $kid    = $header['kid'] ?? null;

        if (! is_string($kid)) {
            throw new InvalidTokenException('JWT missing kid header');
        }

        $publicKey = InMemory::plainText($this->jwksService->getPublicKey($kid));

        $config = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText('verification-only'), // signing key no se usa en validación
            $publicKey,
        );

        $constraints = [
            new SignedWith(new Sha256(), $publicKey),
            new IssuedBy(config('auth.jwt_issuer')),
            new LooseValidAt(new class implements ClockInterface {
                public function now(): \DateTimeImmutable
                {
                    return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                }
            })
        ];

        $config->setValidationConstraints(...$constraints);

        // Las excepciones de lcobucci no se encadenan: su traza lleva el token como argumento. Y al
        // leerlo, su mensaje puede citar el contenido, que aún no se sabe de quién es.
        try {
            $token = $config->parser()->parse($rawToken);
        } catch (\Throwable $e) {
            throw new InvalidTokenException('JWT could not be parsed: '.class_basename($e));
        }

        try {
            $config->validator()->assert($token, ...$config->validationConstraints());
        } catch (RequiredConstraintsViolated $e) {
            $violated = array_column($e->violations(), 'constraint');

            throw $violated === [LooseValidAt::class] && $token->isExpired(new \DateTimeImmutable())
                ? new ExpiredTokenException($e->getMessage())
                : new InvalidTokenException($e->getMessage());
        } catch (\Throwable $e) {
            throw new RuntimeException('JWT signature could not be checked: '.$e->getMessage());
        }

        // LooseValidAt solo comprueba `exp` si viene: un token sin caducidad valdría para
        // siempre. StrictValidAt no sirve porque exige también `nbf`, que Keycloak no emite.
        if (! $token->claims()->has(RegisteredClaims::EXPIRATION_TIME)) {
            throw new InvalidTokenException('JWT missing exp claim');
        }

        $claims = $token->claims()->all();
        $this->assertAccessTokenType($claims);
        $this->assertAudienceOrAuthorizedParty($claims, config('auth.jwt_audience'));

        return $claims;
    }

    /**
     * Solo se aceptan tokens de acceso. Keycloak emite varios tipos de token con el mismo
     * emisor y los distingue por el claim `typ`: `Bearer` (acceso), `ID` (ID token),
     * `Refresh`, `Offline`, `Logout`... El ID token se firma con la misma clave RS256 y
     * lleva el cliente de la SPA en `aud` y `azp`, así que sin esta comprobación pasaría
     * como token de acceso.
     *
     * Un token sin `typ` también se rechaza: Keycloak lo pone siempre, así que un token
     * sin él no es un token de acceso de Keycloak.
     *
     * @param array<string, mixed> $claims
     */
    private function assertAccessTokenType(array $claims): void
    {
        $type = $claims['typ'] ?? null;

        if ($type !== self::ACCESS_TOKEN_TYPE) {
            throw new InvalidTokenException(sprintf(
                'JWT is not an access token. expected typ=%s, typ=%s',
                self::ACCESS_TOKEN_TYPE,
                is_string($type) ? $type : 'null',
            ));
        }
    }

    /**
     * Keycloak suele emitir "azp" para public clients y no siempre incluye "aud".
     * Aceptamos cualquiera de los dos para la validación de audiencia esperada.
     * $expectedAudience puede ser una lista separada por comas para aceptar tokens
     * de múltiples servicios (ej. sidebar compartido entre SPAs).
     *
     * @param array<string, mixed> $claims
     */
    private function assertAudienceOrAuthorizedParty(array $claims, mixed $expectedAudience): void
    {
        if (! is_string($expectedAudience) || trim($expectedAudience) === '') {
            return; // empty audience: skip check (only reachable in testing env — production guard is in handle())
        }

        $rawAllowed = array_filter(array_map('trim', explode(',', $expectedAudience)));
        if (count($rawAllowed) > 10) {
            Log::warning('jwt.audience_config_oversized', ['count' => count($rawAllowed)]);
        }
        $allowed = array_slice($rawAllowed, 0, 10);
        $azp = is_string($claims['azp'] ?? null) ? $claims['azp'] : null;
        $audClaim = $claims['aud'] ?? null;

        $audiences = [];
        if (is_string($audClaim) && $audClaim !== '') {
            $audiences[] = $audClaim;
        } elseif (is_array($audClaim)) {
            foreach ($audClaim as $audience) {
                if (is_string($audience) && $audience !== '') {
                    $audiences[] = $audience;
                }
            }
        }

        foreach ($allowed as $expected) {
            if (in_array($expected, $audiences, true) || $azp === $expected) {
                return;
            }
        }

        throw new InvalidTokenException(
            sprintf(
                'JWT audience mismatch. expected=%s, aud=%s, azp=%s',
                $expectedAudience,
                json_encode($audiences, JSON_UNESCAPED_SLASHES) ?: '[]',
                $azp ?? 'null'
            )
        );
    }

    /**
     * Construye el perfil del usuario a partir de los claims JWT y lo cachea en Redis (TTL 5 min).
     * El perfil se deposita en el atributo 'jwt_user' del request.
     * Auth::user() / $request->user() lo resuelven de forma diferida a través del guard
     * 'api' (jwt-token) registrado en AppServiceProvider::boot().
     */
    private function setCurrentUser(Request $request, array $claims): void
    {
        $userId = $claims['sub'] ?? null;

        if ($userId === null) {
            throw new InvalidTokenException('JWT missing sub claim');
        }

        $profile = [
            'id'                  => $claims['sub'],
            'email'               => $claims['email'] ?? null,
            'name'                => $claims['name'] ?? null,
            'first_name'          => $claims['given_name'] ?? null,
            'last_name'           => $claims['family_name'] ?? null,
            'username'            => $claims['preferred_username'] ?? $claims['username'] ?? null,
            'department'          => $claims['department'] ?? $claims['departamento'] ?? null,
            'organization_id'     => $claims['organization_id'] ?? $claims['org_id'] ?? null,
            'roles'               => $claims['realm_access']['roles'] ?? [],
            'locale'              => $claims['locale'] ?? null,
            'scope'               => $claims['scope'] ?? '',
            // El contexto académico (study_type_ids/study_ids/module_ids/team_ids) NO
            // viene del JWT — se resuelve en AcademicDataReader leyendo Odoo vía FDW.
            // Mantener aquí sólo identidad y permisos de Keycloak.
        ];

        // La clave lleva todo el perfil: un cambio en Keycloak (retirar un rol, corregir el
        // departamento) se ve con el siguiente token y no al caducar la entrada.
        // JSON_THROW_ON_ERROR: un json_encode fallido daría sha1('') y una clave común.
        $profileHash = sha1(json_encode($profile, JSON_THROW_ON_ERROR));

        $profile = Cache::remember("jwt_user:{$userId}:{$profileHash}", 300, static fn (): array => $profile);

        $request->attributes->set('jwt_user', $profile);

        $allowedLocales = ['es', 'va', 'en'];
        $locale = $profile['locale'] ?? null;
        if ($locale && in_array($locale, $allowedLocales, true)) {
            App::setLocale($locale);
        }
    }
}
