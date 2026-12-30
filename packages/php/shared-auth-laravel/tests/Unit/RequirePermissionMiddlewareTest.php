<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Maya\Auth\Middleware\RequirePermissionMiddleware;

function permRequest(?array $jwtUser): Request
{
    $request = Request::create('/api/test', 'GET');
    if ($jwtUser !== null) {
        $request->attributes->set('jwt_user', $jwtUser);
    }
    return $request;
}

function permMiddleware(): RequirePermissionMiddleware
{
    return new RequirePermissionMiddleware();
}

beforeEach(function () {
    Cache::flush();
});

// ─── Fail closed: no authenticated user ──────────────────────────────────────

it('returns 401 when jwt_user attribute is missing (fail closed)', function () {
    $called = false;
    $response = permMiddleware()->handle(
        permRequest(null),
        function ($r) use (&$called) {
            $called = true;
            return response()->json(['ok' => true]);
        },
        'alerts.manage',
    );

    expect($response->getStatusCode())->toBe(401);
    expect($called)->toBeFalse();
});

// ─── Authenticated but missing permission ────────────────────────────────────

it('returns 403 without leaking the permission slug when permission is missing', function () {
    DB::shouldReceive('table->where->where->exists')->andReturn(false);

    $response = permMiddleware()->handle(
        permRequest(['id' => 'user-1']),
        fn ($r) => response()->json(['ok' => true]),
        'alerts.manage',
    );

    expect($response->getStatusCode())->toBe(403);
    expect($response->getContent())->not->toContain('alerts.manage');
});

// ─── Authenticated with permission ───────────────────────────────────────────

it('passes through when the user has the permission', function () {
    DB::shouldReceive('table->where->where->exists')->andReturn(true);

    $called = false;
    $response = permMiddleware()->handle(
        permRequest(['id' => 'user-1']),
        function ($r) use (&$called) {
            $called = true;
            return response()->json(['ok' => true]);
        },
        'alerts.manage',
    );

    expect($called)->toBeTrue();
    expect($response->getStatusCode())->toBe(200);
});

// ─── Cached result ───────────────────────────────────────────────────────────

it('answers the same from the cache without querying again', function (bool $granted, int $status) {
    DB::shouldReceive('table->where->where->exists')->once()->andReturn($granted);

    $statuses = array_map(fn () => permMiddleware()->handle(
        permRequest(['id' => 'user-1']),
        fn ($r) => response()->json(['ok' => true]),
        'alerts.manage',
    )->getStatusCode(), [1, 2]);

    expect($statuses)->toBe([$status, $status]);
})->with([
    'granted' => [true, 200],
    'denied' => [false, 403],
]);

it('un permiso guardado en la caché no concede otro ni vale para otro usuario', function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    Schema::create('user_resolved_permissions', function ($table) {
        $table->string('user_id');
        $table->string('permission_slug');
    });
    DB::table('user_resolved_permissions')->insert(['user_id' => 'user-1', 'permission_slug' => 'dms.view']);

    $status = fn (string $user, string $permission): int => permMiddleware()
        ->handle(permRequest(['id' => $user]), fn () => response()->json(['ok' => true]), $permission)
        ->getStatusCode();

    expect($status('user-1', 'dms.view'))->toBe(200)
        ->and($status('user-1', 'users.admin'))->toBe(403)
        ->and($status('user-2', 'dms.view'))->toBe(403);
});

// ─── Avería: ni pasa ni es un 403 ────────────────────────────────────────────

it('responde 503 sin dejar pasar si no puede leer el permiso', function () {
    Exceptions::fake();
    DB::shouldReceive('table->where->where->exists')->andThrow(new RuntimeException('server closed the connection'));

    $called = false;
    $response = permMiddleware()->handle(
        permRequest(['id' => 'user-1']),
        function () use (&$called) {
            $called = true;

            return response()->json(['ok' => true]);
        },
        'alerts.manage',
    );

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('5')
        ->and($response->getContent())->not->toContain('alerts.manage')
        ->and($called)->toBeFalse();
    Exceptions::assertReportedCount(1);
});
