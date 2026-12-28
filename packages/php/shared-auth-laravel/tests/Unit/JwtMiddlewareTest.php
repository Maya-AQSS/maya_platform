<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Maya\Auth\Contracts\JwksServiceInterface;
use Maya\Auth\Exceptions\InvalidTokenException;
use Maya\Auth\JwksService;
use Maya\Auth\Middleware\JwtMiddleware;

function makeRequest(?string $token = null): Request
{
    $request = Request::create('/api/test', 'GET');
    if ($token !== null) {
        $request->headers->set('Authorization', "Bearer {$token}");
    }
    return $request;
}

function loadToken(string $name): string
{
    return trim(file_get_contents(__DIR__ . "/../Fixtures/{$name}.txt"));
}

function jwtMiddleware(): JwtMiddleware
{
    return app(JwtMiddleware::class);
}

/**
 * Firma en el momento un token como los de Keycloak (clave y kid de los fixtures, emisor y
 * audiencia de TestCase), con `typ: Bearer` y caducidad dentro de 5 minutos por defecto.
 * $claims sobreescribe o añade claims (null quita el claim); $expiresIn null = sin `exp`.
 *
 * @param array<string, mixed> $claims
 */
function mintToken(array $claims = [], ?string $expiresIn = '+5 minutes'): string
{
    $fixtures = __DIR__ . '/../Fixtures';
    $config = Configuration::forAsymmetricSigner(
        new Sha256(),
        InMemory::plainText(file_get_contents("{$fixtures}/test-private.pem")),
        InMemory::plainText(file_get_contents("{$fixtures}/test-public.pem")),
    );

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $builder = $config->builder()
        ->issuedBy(config('auth.jwt_issuer'))
        ->permittedFor('maya-test-service')
        ->relatedTo('test-user-uuid-0001')
        ->withHeader('kid', 'test-key-2026')
        ->issuedAt($now->modify('-1 minute'));

    $claims = array_merge(['typ' => 'Bearer', 'azp' => 'maya-test-service'], $claims);
    foreach ($claims as $name => $value) {
        if ($value !== null) {
            $builder = $builder->withClaim($name, $value);
        }
    }

    if ($expiresIn !== null) {
        $builder = $builder->expiresAt($now->modify($expiresIn));
    }

    return $builder->getToken($config->signer(), $config->signingKey())->toString();
}

/**
 * Pasa el token por el middleware y devuelve [código HTTP, entrada de log del fallo o null].
 *
 * @return array{0: int, 1: array<string, mixed>|null}
 */
function handleAndCaptureFailure(string $token): array
{
    $logged = [];
    Log::listen(function ($event) use (&$logged) {
        $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });

    $response = jwtMiddleware()->handle(makeRequest($token), fn ($r) => response()->json(['ok' => true]));
    $entry = collect($logged)->first(fn ($e) => $e['message'] === 'JWT authentication failed');

    return [$response->getStatusCode(), $entry];
}

beforeEach(function () {
    Http::fake(['*' => Http::response(json_decode(
        file_get_contents(__DIR__ . '/../Fixtures/jwks.json'),
        true
    ), 200)]);
    Cache::flush();
});

// ─── Missing token ─────────────────────────────────────────────────────────

it('returns 401 when Authorization header is missing', function () {
    $response = jwtMiddleware()->handle(makeRequest(), fn ($r) => response()->json(['ok' => true]));
    expect($response->getStatusCode())->toBe(401);
});

it('returns 401 when Authorization is not Bearer format', function () {
    $request = makeRequest();
    $request->headers->set('Authorization', 'Basic dXNlcjpwYXNz');
    $response = jwtMiddleware()->handle($request, fn ($r) => response()->json(['ok' => true]));
    expect($response->getStatusCode())->toBe(401);
});

// ─── Valid token ───────────────────────────────────────────────────────────

it('passes through and sets jwt_user for valid token', function () {
    $token = loadToken('jwt-valid');
    $request = makeRequest($token);

    $called = false;
    $response = jwtMiddleware()->handle($request, function ($r) use (&$called) {
        $called = true;
        $jwtUser = $r->attributes->get('jwt_user');
        expect($jwtUser)->not->toBeNull();
        expect($jwtUser['id'])->toBe('test-user-uuid-0001');
        return response()->json(['ok' => true]);
    });

    expect($called)->toBeTrue();
    expect($response->getStatusCode())->toBe(200);
});

// ─── Expired token ─────────────────────────────────────────────────────────

it('returns 401 for expired token', function () {
    $token = loadToken('jwt-expired');
    $response = jwtMiddleware()->handle(makeRequest($token), fn ($r) => response()->json(['ok' => true]));
    expect($response->getStatusCode())->toBe(401);
});

it('logs expired token at info level with JWT-EXPIRED code (not warning)', function () {
    $logged = [];
    Log::listen(function ($event) use (&$logged) {
        $logged[] = [
            'level'   => $event->level,
            'message' => $event->message,
            'context' => $event->context,
        ];
    });

    $token = loadToken('jwt-expired');
    jwtMiddleware()->handle(makeRequest($token), fn ($r) => response()->json(['ok']));

    $entry = collect($logged)->first(fn ($e) => $e['message'] === 'JWT authentication failed');
    expect($entry)->not->toBeNull();
    expect($entry['level'])->toBe('info');
    expect($entry['context']['error_code'])->toBe('JWT-EXPIRED');
});

it('logs malformed/invalid token at warning level with JWT-INVALID code', function () {
    $logged = [];
    Log::listen(function ($event) use (&$logged) {
        $logged[] = [
            'level'   => $event->level,
            'message' => $event->message,
            'context' => $event->context,
        ];
    });

    jwtMiddleware()->handle(makeRequest('not.a.valid.jwt.at.all'), fn ($r) => response()->json(['ok']));

    $entry = collect($logged)->first(fn ($e) => $e['message'] === 'JWT authentication failed');
    expect($entry)->not->toBeNull();
    expect($entry['level'])->toBe('warning');
    expect($entry['context']['error_code'])->toBe('JWT-INVALID');
});

/**
 * Niveles con los que se anota cada petición fallida.
 *
 * @return list<string>
 */
function failureLevels(Request ...$requests): array
{
    $levels = [];
    Log::listen(function ($event) use (&$levels) {
        $levels[] = $event->level;
    });

    foreach ($requests as $request) {
        jwtMiddleware()->handle($request, fn ($r) => response()->json(['ok']));
    }

    return $levels;
}

it('una petición sin token no llega a warning', function () {
    expect(failureLevels(makeRequest(), makeRequest()))->toBe(['info', 'info']);
});

it('avisa una vez por minuto de cada motivo y cada IP', function () {
    $malformed = makeRequest('x');
    $forged = makeRequest(forgedToken([]));
    $otherIp = makeRequest('x');
    $otherIp->server->set('REMOTE_ADDR', '10.0.0.9');

    expect(failureLevels($malformed, $malformed, $forged, $otherIp, $malformed))
        ->toBe(['warning', 'info', 'warning', 'warning', 'info']);

    $this->travel(61)->seconds();
    expect(failureLevels($malformed)[0])->toBe('warning');
});

it('avisa una vez por minuto aunque la caché esté caída', function () {
    Cache::extend('caida', fn () => throw new RuntimeException('Connection refused'));
    config(['cache.default' => 'caida', 'cache.stores.caida' => ['driver' => 'caida']]);
    Cache::store('file')->flush();
    $malformed = makeRequest('x');

    expect(failureLevels($malformed, $malformed, $malformed))->toBe(['warning', 'info', 'info']);
});

it('avisa siempre si la caché no permite contar', function () {
    Cache::shouldReceive('add')->andThrow(new RuntimeException('Redis caído'));

    expect(failureLevels(makeRequest('x'), makeRequest('x')))->toBe(['warning', 'warning']);
});

// ─── exp obligatorio y solo tokens de acceso (typ = Bearer) ────────────────

it('accepts a freshly minted access token (typ Bearer, exp in 5 minutes)', function () {
    [$status, $failure] = handleAndCaptureFailure(mintToken());
    expect($status)->toBe(200);
    expect($failure)->toBeNull();
});

it('returns 401 for a token without exp (LooseValidAt would let it live forever)', function () {
    [$status, $failure] = handleAndCaptureFailure(mintToken(expiresIn: null));
    expect($status)->toBe(401);
    expect($failure['level'])->toBe('warning');
    expect($failure['context']['error_code'])->toBe('JWT-INVALID');
    expect($failure['context']['reason'])->toContain('JWT missing exp claim');
});

it('returns 401 for an access token expired a minute ago, logged as JWT-EXPIRED', function () {
    [$status, $failure] = handleAndCaptureFailure(mintToken(expiresIn: '-1 minute'));
    expect($status)->toBe(401);
    expect($failure['level'])->toBe('info');
    expect($failure['context']['error_code'])->toBe('JWT-EXPIRED');
});

/** Token sin firmar con esa cabecera y esos claims, como el que puede enviar cualquiera. */
function forgedToken(array $claims, string $kid = 'test-key-2026'): string
{
    $encode = fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

    return implode('.', [$encode(['alg' => 'RS256', 'kid' => $kid]), $encode($claims), 'firma']);
}

it('un token caducado que no es nuestro no se anota como caducado', function () {
    [$status, $failure] = handleAndCaptureFailure(forgedToken(['iss' => config('auth.jwt_issuer'), 'exp' => 1000]));

    expect($status)->toBe(401)
        ->and($failure['level'])->toBe('warning')
        ->and($failure['context']['error_code'])->toBe('JWT-INVALID');
});

it('el log de un token sin verificar no repite lo que lleva dentro', function (array $claims, string $kid) {
    [$status, $failure] = handleAndCaptureFailure(forgedToken($claims, $kid));

    expect($status)->toBe(401)
        ->and($failure['level'])->toBe('warning')
        ->and($failure['context']['reason'])->not->toContain('INTRUSO')->not->toContain('expired');
})->with([
    'en el kid' => [[], "The token is expired INTRUSO\0"],
    'en un kid que solo falta en el JWKS' => [[], 'INTRUSO'],
    'en una fecha' => [['exp' => "The token is expired INTRUSO\0"], 'test-key-2026'],
]);

it('returns 401 for a Keycloak ID token (typ ID), even with the right aud and azp', function () {
    [$status, $failure] = handleAndCaptureFailure(mintToken(['typ' => 'ID']));
    expect($status)->toBe(401);
    expect($failure['level'])->toBe('warning');
    expect($failure['context']['error_code'])->toBe('JWT-INVALID');
    expect($failure['context']['reason'])->toContain('expected typ=Bearer, typ=ID');
});

it('returns 401 for a Keycloak refresh token (typ Refresh)', function () {
    [$status, $failure] = handleAndCaptureFailure(mintToken(['typ' => 'Refresh']));
    expect($status)->toBe(401);
    expect($failure['context']['error_code'])->toBe('JWT-INVALID');
    expect($failure['context']['reason'])->toContain('typ=Refresh');
});

it('returns 401 for a token without typ (Keycloak always sets it)', function () {
    [$status, $failure] = handleAndCaptureFailure(mintToken(['typ' => null]));
    expect($status)->toBe(401);
    expect($failure['context']['error_code'])->toBe('JWT-INVALID');
    expect($failure['context']['reason'])->toContain('typ=null');
});

it('returns 401 for typ with another case (bearer): the comparison is exact', function () {
    [$status] = handleAndCaptureFailure(mintToken(['typ' => 'bearer']));
    expect($status)->toBe(401);
});

// ─── Unknown kid ───────────────────────────────────────────────────────────

it('returns 401 for token with unknown kid', function () {
    // Bind a JwksService that always throws — avoids Http::fake stacking issues in beforeEach
    $this->instance(JwksServiceInterface::class, new class implements JwksServiceInterface {
        public function getPublicKey(string $kid): string {
            throw new InvalidTokenException("JWKS key not found for kid: {$kid}");
        }
        public function invalidateCache(): void {}
    });

    $token = loadToken('jwt-valid');
    $response = app(JwtMiddleware::class)->handle(makeRequest($token), fn ($r) => response()->json(['ok' => true]));
    expect($response->getStatusCode())->toBe(401);
});

// ─── Malformed token ───────────────────────────────────────────────────────

it('returns 401 for malformed JWT (not 3 parts)', function () {
    $response = jwtMiddleware()->handle(makeRequest('not.a.valid.jwt.at.all'), fn ($r) => response()->json(['ok']));
    expect($response->getStatusCode())->toBe(401);
});

// ─── Audience validation ───────────────────────────────────────────────────

it('returns 401 for token with wrong audience', function () {
    $token = loadToken('jwt-wrong-audience');
    $response = jwtMiddleware()->handle(makeRequest($token), fn ($r) => response()->json(['ok' => true]));
    expect($response->getStatusCode())->toBe(401);
});

it('throws RuntimeException in non-testing env when jwt_audience is empty', function () {
    config(['auth.jwt_audience' => '']);

    app()->detectEnvironment(fn () => 'production');
    try {
        $token = loadToken('jwt-valid');
        expect(fn () => jwtMiddleware()->handle(makeRequest($token), fn ($r) => response()->json(['ok']))
        )->toThrow(RuntimeException::class, 'AUTH_JWT_AUDIENCE is not configured');
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('throws in non-testing env when the issuer or the JWKS URL is not configured', function (string $key, string $envName) {
    config([$key => null]);

    app()->detectEnvironment(fn () => 'production');
    try {
        expect(fn () => jwtMiddleware()->handle(makeRequest(loadToken('jwt-valid')), fn ($r) => response()->json(['ok'])))
            ->toThrow(RuntimeException::class, "{$envName} is not configured");
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
})->with([
    'issuer' => ['auth.jwt_issuer', 'JWT_ISSUER'],
    'jwks_url' => ['auth.jwks_url', 'JWKS_URL'],
]);

it('skips audience check silently in testing env when jwt_audience is empty', function () {
    config(['auth.jwt_audience' => '']);

    $token = loadToken('jwt-valid');
    $response = jwtMiddleware()->handle(makeRequest($token), fn ($r) => response()->json(['ok' => true]));
    // In testing env, empty audience is allowed (graceful skip)
    expect($response->getStatusCode())->toBe(200);
});

// ─── DEV_BYPASS_AUTH ──────────────────────────────────────────────────────

it('bypasses auth when dev_bypass_auth=true and env=local', function () {
    config(['auth.dev_bypass_auth' => true]);
    app()->detectEnvironment(fn () => 'local');

    try {
        $called = false;
        $response = jwtMiddleware()->handle(makeRequest(null), function ($r) use (&$called) {
            $called = true;
            $jwtUser = $r->attributes->get('jwt_user');
            expect($jwtUser['email'])->toBe('dev@maya.localhost');
            return response()->json(['ok' => true]);
        });

        expect($called)->toBeTrue();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('does NOT bypass auth when dev_bypass_auth=true but env=production', function () {
    config(['auth.dev_bypass_auth' => true]);
    app()->detectEnvironment(fn () => 'production');

    try {
        $response = jwtMiddleware()->handle(makeRequest(null), fn ($r) => response()->json(['ok']));
        expect($response->getStatusCode())->toBe(401);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

// ─── Redis cache of user profile ────────────────────────────────────────────

it('caches user profile in array store after successful validation', function () {
    $token = loadToken('jwt-valid');
    $request = makeRequest($token);
    jwtMiddleware()->handle($request, fn ($r) => response()->json(['ok']));

    // The key includes a claim hash: jwt_user:{userId}:{claimHash}.
    // Verify by reading the deposited profile instead of guessing the key.
    $jwtUser = $request->attributes->get('jwt_user');
    expect($jwtUser)->not->toBeNull();
    expect($jwtUser['id'])->toBe('test-user-uuid-0001');
});

it('reuses cached user profile on second request without re-parsing JWT', function () {
    $token = loadToken('jwt-valid');
    $middleware = jwtMiddleware();

    $middleware->handle(makeRequest($token), fn ($r) => response()->json(['ok']));
    $middleware->handle(makeRequest($token), fn ($r) => response()->json(['ok']));

    // JWKS was only fetched once (cache hit on second call too)
    Http::assertSentCount(1);
});

it('deposits the same profile when it is read back from the cache', function () {
    $token = loadToken('jwt-valid');
    $first = makeRequest($token);
    $second = makeRequest($token);

    jwtMiddleware()->handle($first, fn ($r) => response()->json(['ok']));
    jwtMiddleware()->handle($second, fn ($r) => response()->json(['ok']));

    expect($second->attributes->get('jwt_user'))->toBe($first->attributes->get('jwt_user'));
});

it('refleja en la siguiente petición lo que ha cambiado en el token', function (array $before, array $after, string $field, mixed $expected) {
    $profile = function (array $claims): array {
        $request = makeRequest(mintToken($claims));
        jwtMiddleware()->handle($request, fn ($r) => response()->json(['ok']));

        return $request->attributes->get('jwt_user');
    };

    $profile($before);

    expect($profile($after)[$field])->toBe($expected);
})->with([
    'rol retirado' => [['realm_access' => ['roles' => ['admin']]], ['realm_access' => ['roles' => []]], 'roles', []],
    'nombre' => [['name' => 'Ana'], ['name' => 'Anna'], 'name', 'Anna'],
    'departamento' => [['department' => 'FP'], ['department' => 'BACH'], 'department', 'BACH'],
    'organización' => [['organization_id' => '1'], ['organization_id' => '2'], 'organization_id', '2'],
    'idioma' => [['locale' => 'es'], ['locale' => 'va'], 'locale', 'va'],
]);

// ─── Averías: 503, nunca 401 ni acceso ───────────────────────────────────────

/** @return array{0: int, 1: bool} código de respuesta y si la petición ha pasado */
function handleWithBrokenBackend(#[SensitiveParameter] string $token): array
{
    $passed = false;
    $response = jwtMiddleware()->handle(makeRequest($token), function () use (&$passed) {
        $passed = true;

        return response()->json(['ok' => true]);
    });

    return [$response->getStatusCode(), $passed];
}

it('responde 503 y lo registra si la caché no responde', function () {
    Exceptions::fake();
    $token = mintToken();
    Cache::shouldReceive('get')->andThrow(new RuntimeException('Connection refused'));

    expect(handleWithBrokenBackend($token))->toBe([503, false]);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Connection refused');
});

it('responde 503 si la caché cae después de validar el token', function () {
    $token = mintToken();
    $this->mock(JwksServiceInterface::class)->shouldReceive('getPublicKey')
        ->andReturn(file_get_contents(__DIR__ . '/../Fixtures/test-public.pem'));
    Cache::shouldReceive('remember')->andThrow(new RuntimeException('Connection refused'));

    expect(handleWithBrokenBackend($token))->toBe([503, false]);
});

it('responde 503 si no hay forma de obtener las claves de Keycloak', function () {
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['*' => Http::response(null, 500)]);

    expect(handleWithBrokenBackend(mintToken()))->toBe([503, false])
        ->and(handleWithBrokenBackend(mintToken()))->toBe([503, false]);
});

it('avisa una vez por minuto de que Keycloak no responde', function () {
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['*' => Http::response(null, 500)]);
    Exceptions::fake();

    foreach (range(1, 3) as $i) {
        jwtMiddleware()->handle(makeRequest(forgedToken([], "kid-{$i}")), fn ($r) => response()->json(['ok']));
    }

    Exceptions::assertReportedCount(1);
});

it('un token con contenido imposible es un 401, no una avería', function (array $claims) {
    expect(handleWithBrokenBackend(forgedToken($claims)))->toBe([401, false]);
})->with([
    'exp que no es fecha' => [['exp' => ['x']]],
    'clave vacía' => [['' => 1]],
    'sin claims' => [[]],
]);

it('un kid que no es texto es un 401', function (mixed $kid) {
    $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'kid' => $kid])), '+/', '-_'), '=');

    expect(handleWithBrokenBackend("{$header}.e30.firma"))->toBe([401, false]);
})->with([[['x']], [null], [7]]);

// ─── El token no llega al log ────────────────────────────────────────────────

/** Si $needle aparece en algún argumento de la traza de $e o de sus previas. */
function traceContains(?Throwable $e, string $needle): bool
{
    for (; $e !== null; $e = $e->getPrevious()) {
        foreach ($e->getTrace() as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                if (is_string($argument) && str_contains($argument, $needle)) {
                    return true;
                }
            }
        }
    }

    return false;
}

it('no escribe el token en el log, ni en el mensaje ni en la traza', function (Closure $break, int $status) {
    // Con los argumentos en las trazas, como sin php.ini de producción.
    ini_set('zend.exception_ignore_args', '0');
    ini_set('zend.exception_string_param_max_len', '100000');
    $file = tempnam(sys_get_temp_dir(), 'jwt-log-');
    config(['logging.default' => 'single', 'logging.channels.single' => ['driver' => 'single', 'path' => $file]]);
    $reported = [];
    Log::listen(function ($event) use (&$reported) {
        $reported[] = $event->context['exception'] ?? null;
    });
    $token = mintToken();
    [, $payload, $signature] = explode('.', $token);

    $break();
    $result = handleWithBrokenBackend($token);

    $log = file_get_contents($file);
    unlink($file);
    ini_restore('zend.exception_ignore_args');
    ini_restore('zend.exception_string_param_max_len');

    expect($result)->toBe([$status, false])
        ->and($log)->not->toBe('')
        ->not->toContain($payload)
        ->not->toContain($signature)
        ->and(array_filter($reported, fn (?Throwable $e): bool => traceContains($e, $token)))->toBe([]);
})->with([
    'token rechazado' => [fn () => config(['auth.jwt_audience' => 'otra']), 401],
    'caché caída' => [fn () => Cache::shouldReceive('get')->andReturnUsing(fn () => throw new RuntimeException('Connection refused')), 503],
    'Keycloak caído' => [function () {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(null, 500)]);
    }, 503],
    'clave de firma ilegible' => [fn () => app()->instance(
        JwksServiceInterface::class,
        Mockery::mock(JwksServiceInterface::class, ['getPublicKey' => 'no es una clave']),
    ), 503],
]);
