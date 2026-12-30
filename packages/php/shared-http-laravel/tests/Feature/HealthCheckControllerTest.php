<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Maya\Http\Controllers\AbstractHealthCheckController;
use Maya\Http\Health\DatabaseHealthCheck;
use Maya\Http\Health\FdwHealthCheck;
use Maya\Http\Health\HealthCheck;
use Maya\Http\Health\RedisHealthCheck;
use Maya\Http\Health\TcpHealthCheck;

class HealthControllerDePrueba extends AbstractHealthCheckController
{
    /** @var array<int, HealthCheck> */
    public static array $checks = [];

    /** @var array<int, HealthCheck>|null */
    public static ?array $readiness = null;

    protected function checks(): array
    {
        return self::$checks;
    }

    protected function readinessChecks(): array
    {
        return self::$readiness ?? parent::readinessChecks();
    }
}

function healthRoutes(array $checks, ?array $readiness = null): void
{
    HealthControllerDePrueba::$checks = $checks;
    HealthControllerDePrueba::$readiness = $readiness;
    Route::get('/health', [HealthControllerDePrueba::class, 'index']);
    Route::get('/health/live', [HealthControllerDePrueba::class, 'live']);
    Route::get('/health/ready', [HealthControllerDePrueba::class, 'ready']);
}

/** Conexión con datos reconocibles que no lleva a ningún sitio. */
function brokenConnection(): string
{
    config(['database.connections.rota' => [
        'driver' => 'sqlite', 'database' => '/ruta/interna/secreta.sqlite', 'prefix' => '',
    ]]);

    return 'rota';
}

it('responde 200 con el estado de cada check', function (): void {
    Redis::shouldReceive('connection->ping')->andReturn('PONG');
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    config(['database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

    healthRoutes([
        new DatabaseHealthCheck('testing'),
        new FdwHealthCheck('sqlite_master', 'fdw', 'testing'),
        new RedisHealthCheck,
        new TcpHealthCheck('rabbitmq', '127.0.0.1', $port),
    ]);

    $ok = ['status' => 'ok'];
    $this->getJson('/health')->assertOk()->assertExactJson([
        'status' => 'ok',
        'checks' => ['database' => $ok, 'fdw' => $ok, 'redis' => $ok, 'rabbitmq' => $ok],
    ]);
    fclose($server);
});

it('responde 503 sin enseñar el detalle, que va al log', function (Closure $check, string $detail): void {
    Log::spy();
    healthRoutes([$check()]);

    foreach (['/health', '/health/ready'] as $path) {
        $response = $this->getJson($path)->assertStatus(503)->assertJsonPath('status', 'degraded');
        expect(array_values($response->json('checks')))->toBe([['status' => 'error']]);
    }

    // El segundo aviso del mismo minuto no llega al registro central.
    foreach (['warning', 'info'] as $level) {
        Log::shouldHaveReceived('log')->withArgs(
            fn (string $logged, string $message, array $context): bool => $logged === $level && str_contains($context['detail'], $detail),
        )->once();
    }
})->with([
    'base de datos' => [fn () => new DatabaseHealthCheck(brokenConnection()), 'secreta.sqlite'],
    'fdw' => [fn () => new FdwHealthCheck('users_fdw', 'fdw', brokenConnection()), 'secreta.sqlite'],
    'tcp' => [fn () => new TcpHealthCheck('rabbitmq', '127.0.0.1', 1), '127.0.0.1:1'],
    'redis' => [function () {
        Redis::shouldReceive('connection->ping')->andThrow(new RuntimeException('Connection refused [redis.interno:6379]'));

        return new RedisHealthCheck;
    }, 'redis.interno'],
    'redis que no contesta' => [function () {
        Redis::shouldReceive('connection->ping')->andReturn(false);

        return new RedisHealthCheck;
    }, 'PING'],
]);

it('avisa una vez por minuto aunque lo caído sea la caché', function (): void {
    Cache::extend('caida', fn () => throw new RuntimeException('Connection refused'));
    config(['cache.default' => 'caida', 'cache.stores.caida' => ['driver' => 'caida']]);
    Cache::store('file')->flush();
    Log::spy();
    healthRoutes([new TcpHealthCheck('rabbitmq', '127.0.0.1', 1)]);

    foreach (range(1, 3) as $request) {
        $this->getJson('/health/ready')->assertStatus(503);
    }

    Log::shouldHaveReceived('log')->withArgs(fn (string $level): bool => $level === 'warning')->once();
    Log::shouldHaveReceived('log')->withArgs(fn (string $level): bool => $level === 'info')->twice();
});

it('no comprueba dependencias en /health/live', function (): void {
    healthRoutes([new DatabaseHealthCheck(brokenConnection())]);

    $this->getJson('/health/live')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('usa en /health/ready solo los checks de readiness', function (): void {
    config(['database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    healthRoutes(
        [new DatabaseHealthCheck('testing'), new TcpHealthCheck('rabbitmq', '127.0.0.1', 1)],
        [new DatabaseHealthCheck('testing')],
    );

    $this->getJson('/health/ready')->assertOk()->assertExactJson([
        'status' => 'ok', 'checks' => ['database' => ['status' => 'ok']],
    ]);
    $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.rabbitmq.status', 'error');
});
