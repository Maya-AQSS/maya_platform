<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Logging\RabbitMQLogChannel;
use Maya\Messaging\Publishers\LogPublisher;
use Maya\Messaging\Publishers\ResilientLogPublisher;
use Maya\Messaging\Support\LocalLog;
use Monolog\Handler\TestHandler;

/** Como en producción (LOG_STACK=stderr,rabbit), con un canal de prueba en lugar de stderr. */
beforeEach(function (): void {
    config([
        'logging.default' => 'stack',
        'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['memoria', 'rabbit']],
        'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.channels.rabbit' => ['driver' => 'custom', 'via' => RabbitMQLogChannel::class, 'level' => 'warning'],
    ]);

    $this->intentos = 0;
    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->andReturnUsing(function (): void {
        $this->intentos++;
        throw new RuntimeException('broker caído');
    });
    $this->app->instance(MessagePublisher::class, $broker);
});

/** @return list<Monolog\LogRecord> */
function registros(string $canal = 'memoria'): array
{
    return Log::channel($canal)->getLogger()->getHandlers()[0]->getRecords();
}

it('avisa una sola vez de que no pudo publicar aunque el canal por defecto pase por RabbitMQ', function (): void {
    Log::error('fallo de negocio');

    expect($this->intentos)->toBe(1)
        ->and(array_column(registros(), 'message'))->toBe(['fallo de negocio', 'log.publish_failed']);
});

it('deja en el log local el evento entero cuando no se puede publicar', function (): void {
    app(ResilientLogPublisher::class)->publishFromThrowable(
        new RuntimeException('FALLO ORIGINAL al guardar el rol 7'), 'critical', 'LAR-AUTH-001', ['role' => 7], 'maya-authorization',
    );

    $registro = registros()[0];

    expect($registro->level->getName())->toBe('CRITICAL')
        ->and($registro->context['error'])->toBe('broker caído')
        ->and($registro->context['log'])->toMatchArray([
            'app' => 'maya-authorization',
            'message' => 'FALLO ORIGINAL al guardar el rol 7',
            'error_code' => 'LAR-AUTH-001',
            'file' => __FILE__,
        ])
        ->and($registro->context['log']['metadata'])->toEqual((object) ['role' => 7]);
});

it('usa el canal configurado si lo hay', function (): void {
    config([
        'messaging.logging.fallback_channel' => 'aparte',
        'logging.channels.aparte' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);

    LocalLog::write('warning', 'aviso');

    expect(array_column(registros('aparte'), 'message'))->toBe(['aviso'])->and(registros())->toBe([]);
});

it('escribe en el log de errores de PHP si no queda ningún canal local o el que hay falla', function (array $canales): void {
    $fichero = tempnam(sys_get_temp_dir(), 'maya');
    $anterior = ini_set('error_log', $fichero);
    config([
        'logging.channels.stack.channels' => $canales,
        'logging.channels.roto' => ['driver' => 'single', 'path' => '/proc/no-se-puede/escribir.log'],
    ]);

    try {
        LocalLog::write('error', 'aviso sin canal', ['cola' => 'audit.ingest']);

        expect(file_get_contents($fichero))->toContain('aviso sin canal')->toContain('audit.ingest');
    } finally {
        ini_set('error_log', (string) $anterior);
        unlink($fichero);
    }
})->with(['solo rabbit' => [['rabbit']], 'canal que falla' => [['roto', 'rabbit']]]);
