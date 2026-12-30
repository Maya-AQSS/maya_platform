<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Maya\Auth\Exceptions\InvalidTokenException;
use Maya\Auth\Exceptions\JwksUnavailableException;
use Maya\Auth\JwksService;

$fixtureDir = __DIR__ . '/../Fixtures';

// Helper: load the reference JWKS as array
function loadJwks(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../Fixtures/jwks.json'), true);
}

function loadExpectedPem(): string
{
    return file_get_contents(__DIR__ . '/../Fixtures/expected-pem.pem');
}

// ─── parseJwks + PEM encoding ─────────────────────────────────────────────────

it('parses JWKS and returns kid → PEM map via getPublicKey', function () use ($fixtureDir) {
    $jwks     = loadJwks();
    $expected = loadExpectedPem();

    Http::fake(['*' => Http::response($jwks, 200)]);

    $service   = app(JwksService::class);
    $publicKey = $service->getPublicKey('test-key-2026');

    expect($publicKey)->toBe($expected);
});

it('produces PEM byte-identical to openssl reference', function () use ($fixtureDir) {
    $jwks        = loadJwks();
    $expectedPem = loadExpectedPem();

    Http::fake(['*' => Http::response($jwks, 200)]);
    Cache::flush();

    $service   = app(JwksService::class);
    $publicKey = $service->getPublicKey('test-key-2026');

    expect($publicKey)->toBe($expectedPem);
});

it('filters out non-RSA and non-sig keys from JWKS', function () {
    $validKey = array_merge(loadJwks()['keys'][0], ['kid' => 'only-valid']);
    $jwks = [
        'keys' => [
            ['kty' => 'EC',  'use' => 'sig', 'kid' => 'ec-key'],
            ['kty' => 'RSA', 'use' => 'enc', 'kid' => 'rsa-enc', 'n' => $validKey['n'], 'e' => $validKey['e']],
            $validKey,
        ],
    ];

    // Only one call: cache miss → fetch → only-valid survives the filter
    Http::fake(['*' => Http::response($jwks, 200)]);
    Cache::flush();

    $service = app(JwksService::class);

    // EC and RSA-enc keys must not be exposed
    expect(fn () => $service->getPublicKey('ec-key'))->toThrow(RuntimeException::class);
    expect(fn () => $service->getPublicKey('rsa-enc'))->toThrow(RuntimeException::class);
    // The RSA-sig key must be resolvable
    expect($service->getPublicKey('only-valid'))->not->toBeNull();
});

it('rejects JWK with wrong alg field (not RS256)', function () {
    $jwks = loadJwks();
    $jwks['keys'][0]['alg'] = 'RS384';

    Http::fake(['*' => Http::response($jwks, 200)]);
    Cache::flush();

    $service = app(JwksService::class);

    expect(fn () => $service->getPublicKey('test-key-2026'))->toThrow(RuntimeException::class);
});

it('returns RSA sig key with explicit RS256 alg', function () {
    Http::fake(['*' => Http::response(loadJwks(), 200)]);
    Cache::flush();

    $service = app(JwksService::class);
    $key = $service->getPublicKey('test-key-2026');

    expect($key)->not->toBeNull();
});

// ─── Caching ──────────────────────────────────────────────────────────────────

it('caches JWKS in array store after first fetch', function () {
    Http::fake(['*' => Http::response(loadJwks(), 200)]);
    Cache::flush();

    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026');
    $service->getPublicKey('test-key-2026'); // second call should use cache

    Http::assertSentCount(1);
});

it('refetches JWKS when kid is not in cache', function () {
    // Prime cache with a JWKS that doesn't have our kid
    $otherJwks = ['keys' => [
        array_merge(loadJwks()['keys'][0], ['kid' => 'other-kid']),
    ]];

    Http::fake(['*' => Http::sequence()
        ->push($otherJwks, 200)
        ->push(loadJwks(), 200),
    ]);
    Cache::flush();

    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026'); // triggers: first fetch → not found → force refetch

    Http::assertSentCount(2);
});

it('logs warning and falls back to cache when forced refetch returns 500', function () {
    // Sequence: first fetch primes cache, forced refetch gets 500
    Http::fake(['*' => Http::sequence()
        ->push(loadJwks(), 200)
        ->push(null, 500),
    ]);
    Cache::flush();
    Log::spy();

    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026'); // primes cache

    // Requesting an unknown kid triggers: cache hit → not found → force refetch (500) → fallback to cache → kid not in cache → throw
    expect(fn () => $service->getPublicKey('missing-kid'))
        ->toThrow(RuntimeException::class, 'JWKS key not found');

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn ($msg) => str_contains($msg, 'JWKS fetch failed'));
});

it('resolves from cache when JWKS endpoint is down (no HTTP call needed)', function () {
    // Sequence with a single valid response — if a second HTTP call were made the sequence would throw
    Http::fake(['*' => Http::sequence()
        ->push(loadJwks(), 200),
    ]);
    Cache::flush();

    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026'); // primes cache (1 HTTP call)

    // Second request resolves from cache — no HTTP call needed
    $key = $service->getPublicKey('test-key-2026');
    expect($key)->not->toBeNull();

    Http::assertSentCount(1);
});

it('throws when kid not found even after forced refetch', function () {
    Http::fake(['*' => Http::response(loadJwks(), 200)]);
    Cache::flush();

    $service = app(JwksService::class);

    expect(fn () => $service->getPublicKey('nonexistent-kid'))->toThrow(
        RuntimeException::class,
        'JWKS key not found'
    );
});

// ─── Límite de peticiones por kid desconocido ─────────────────────────────────

/** JWKS con las mismas claves de los fixtures pero otros kid. */
function jwksWithKids(string ...$kids): array
{
    return ['keys' => array_map(
        fn (string $kid): array => array_merge(loadJwks()['keys'][0], ['kid' => $kid]),
        $kids,
    )];
}

it('no pide el JWKS a Keycloak por cada kid desconocido', function () {
    Http::fake(['*' => Http::response(loadJwks(), 200)]);
    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026');

    foreach (range(1, 20) as $i) {
        expect(fn () => $service->getPublicKey("inventado-{$i}"))->toThrow(InvalidTokenException::class);
    }

    Http::assertSentCount(2);
    expect($service->getPublicKey('test-key-2026'))->toBeString();
});

it('tampoco con la caché vacía y Keycloak caído, y lo distingue de un token malo', function () {
    Http::fake(['*' => Http::response(null, 500)]);
    $service = app(JwksService::class);

    foreach (range(1, 20) as $i) {
        expect(fn () => $service->getPublicKey("kid-{$i}"))->toThrow(JwksUnavailableException::class);
    }

    Http::assertSentCount(1);
});

it('acepta la clave de una rotación a los pocos segundos aunque lleguen kid desconocidos', function () {
    Http::fake(['*' => Http::sequence()
        ->push(jwksWithKids('vieja'))
        ->push(jwksWithKids('vieja'))
        ->push(jwksWithKids('vieja', 'nueva')),
    ]);
    $service = app(JwksService::class);
    $service->getPublicKey('vieja');
    expect(fn () => $service->getPublicKey('inventado'))->toThrow(InvalidTokenException::class);

    $this->travel(6)->seconds();

    expect($service->getPublicKey('nueva'))->toBeString();
});

it('rechaza un kid que Keycloak no emitiría sin preguntarle ni repetirlo en el error', function (string $kid) {
    Http::fake();

    try {
        app(JwksService::class)->getPublicKey($kid);
        $error = null;
    } catch (InvalidTokenException $e) {
        $error = $e->getMessage();
    }

    expect($error)->toBe('JWT kid header is not valid');
    Http::assertNothingSent();
})->with([
    'vacío' => [''],
    'desmesurado' => [str_repeat('k', 256)],
    'con un carácter nulo' => ["a\0b"],
    'con un salto de línea al final' => ["clave\n"],
    'con una frase' => ['The token is expired'],
]);

it('mientras otra petición refresca las claves, sirve la reserva sin esperar', function () {
    Http::fake(['*' => Http::response(loadJwks(), 200)]);
    Sleep::fake();
    app(JwksService::class)->getPublicKey('test-key-2026');
    $this->travel(2)->hours();
    Cache::lock('jwks_keys:lock', 10)->get();

    expect(app(JwksService::class)->getPublicKey('test-key-2026'))->toBeString();

    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

it('si no tiene la clave, espera a esa petición y no lanza otra', function () {
    Http::fake();
    $lock = Cache::lock('jwks_keys:lock', 60);
    $lock->get();
    Sleep::fake(syncWithCarbon: true);
    Sleep::whenFakingSleep(function () use ($lock): void {
        Cache::put('jwks_keys', ['kid-nuevo' => 'PEM'], 3600);
        Cache::put('jwks_keys:reserve', ['kid-nuevo' => 'PEM'], 3600);
        $lock->release();
    });

    expect(app(JwksService::class)->getPublicKey('kid-nuevo'))->toBe('PEM');

    Http::assertNothingSent();
});

it('no espera para siempre: si el JWKS no llega, es una avería', function () {
    Http::fake();
    Sleep::fake(syncWithCarbon: true);
    Cache::lock('jwks_keys:lock', 60)->get();

    expect(fn () => app(JwksService::class)->getPublicKey('kid-nuevo'))->toThrow(JwksUnavailableException::class);
});

// ─── Copia de reserva ─────────────────────────────────────────────────────────

it('sirve la última clave conocida si Keycloak falla con el TTL vencido', function (mixed $body, int $status) {
    Http::fake(['*' => Http::sequence()->push(loadJwks())->whenEmpty(Http::response($body, $status))]);
    $pem = app(JwksService::class)->getPublicKey('test-key-2026');

    $this->travel(2)->hours();

    expect(app(JwksService::class)->getPublicKey('test-key-2026'))->toBe($pem);
})->with([
    'caído' => [null, 500],
    'responde algo que no es un JWKS' => ['<html>Mantenimiento</html>', 200],
]);

it('la reserva caduca a las 24 horas', function () {
    Http::fake(['*' => Http::sequence()->push(loadJwks())->whenEmpty(Http::response(null, 500))]);
    app(JwksService::class)->getPublicKey('test-key-2026');

    $this->travel(25)->hours();

    expect(fn () => app(JwksService::class)->getPublicKey('test-key-2026'))->toThrow(JwksUnavailableException::class);
});

it('la reserva no revive una clave que Keycloak ya no publica', function () {
    Http::fake(['*' => Http::sequence()
        ->push(jwksWithKids('retirada'))
        ->push(jwksWithKids('vigente'))
        ->whenEmpty(Http::response(null, 500)),
    ]);
    $service = app(JwksService::class);
    $service->getPublicKey('retirada');
    $this->travel(2)->hours();
    $service->getPublicKey('vigente');

    $this->travel(2)->hours();

    expect(fn () => $service->getPublicKey('retirada'))->toThrow(RuntimeException::class);
});

it('invalidateCache borra también la reserva', function () {
    Http::fake(['*' => Http::sequence()->push(loadJwks())->whenEmpty(Http::response(null, 500))]);
    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026');

    $service->invalidateCache();

    expect(fn () => $service->getPublicKey('test-key-2026'))->toThrow(JwksUnavailableException::class);
});

// ─── Claves que no sirven ─────────────────────────────────────────────────────

it('no guarda una lista vacía y deja de aceptar las claves anteriores', function () {
    Http::fake(['*' => Http::sequence()->push(loadJwks())->push(['keys' => []])->push(loadJwks())]);
    Log::spy();
    $service = app(JwksService::class);
    $service->getPublicKey('test-key-2026');
    $this->travel(2)->hours();

    expect(fn () => $service->getPublicKey('test-key-2026'))->toThrow(JwksUnavailableException::class);
    expect(Cache::get('jwks_keys'))->toBeNull();
    Log::shouldHaveReceived('error')->once();

    $this->travel(6)->seconds();
    expect($service->getPublicKey('test-key-2026'))->toBeString();
});

it('salta y registra las claves sin kid o ilegibles, y usa las demás', function (array $broken) {
    $valid = loadJwks()['keys'][0];
    Http::fake(['*' => Http::response(['keys' => [array_diff_key(array_merge($valid, $broken), array_flip(array_keys($broken, null, true))), $valid]])]);
    Log::spy();

    expect(app(JwksService::class)->getPublicKey('test-key-2026'))->toBeString();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'skipped'));
})->with([
    'sin kid' => [['kid' => null]],
    'kid que los tokens no pueden llevar' => [['kid' => 'clave con espacios']],
    'sin módulo' => [['kid' => 'rota', 'n' => null]],
    'módulo que no es texto' => [['kid' => 'rota', 'n' => ['x']]],
]);
