<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Jobs\RetryAmqpPublishJob;
use Maya\Messaging\Publishers\AlertPublisher;
use Maya\Messaging\Publishers\NotificationPublisher;

/** Publicador que anota lo que recibe y falla si `$caido`. */
function brokerDeAlertas(array &$envios, bool $caido = false): AlertPublisher
{
    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->andReturnUsing(function (...$args) use (&$envios, $caido): void {
        $envios[] = $args;
        if ($caido) {
            throw new RuntimeException('broker caído');
        }
    });

    return new AlertPublisher($broker, 'maya.alerts', new NotificationPublisher($broker, 'maya.notifications', 'app'));
}

it('avisa de una alerta que no llega a nadie', function (): void {
    $envios = [];
    Log::shouldReceive('warning')->once()->with('alert.no_recipients', Mockery::on(
        fn (array $contexto): bool => $contexto['rule_slug'] === 'disco' && $contexto['severity'] === 'critical',
    ));

    brokerDeAlertas($envios)->publish('disco', 'critical', 'Disco lleno', notifyAll: false);

    expect(array_column($envios, 1))->toBe(['disco.critical']);
});

it('notifica a cada destinatario', function (): void {
    $envios = [];
    Log::shouldReceive('warning')->never();

    brokerDeAlertas($envios)->publish('disco', 'high', 'Disco lleno', notifyAll: false, recipientIds: ['u1', 'u2']);

    expect(array_column($envios, 0))->toBe(['maya.alerts', 'maya.notifications', 'maya.notifications'])
        ->and($envios[2][2]['recipient_keycloak_id'])->toBe('u2');
});

it('reintenta la alerta con el message_id del primer intento', function (): void {
    Queue::fake();
    $envios = [];

    brokerDeAlertas($envios, caido: true)->publish('disco', 'low', 'Disco lleno');

    $reintentos = [];
    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->andReturnUsing(function (...$args) use (&$reintentos): void {
        $reintentos[] = $args;
    });
    Queue::pushed(RetryAmqpPublishJob::class)->each->handle($broker);

    expect($reintentos)->toHaveCount(2)->and(json_encode($reintentos))->toBe(json_encode($envios))
        ->and($envios[0][3]['message_id'])->not->toBeEmpty();
});
