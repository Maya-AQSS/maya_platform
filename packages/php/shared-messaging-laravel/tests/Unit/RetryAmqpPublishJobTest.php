<?php

declare(strict_types=1);

use Maya\Messaging\Jobs\RetryAmqpPublishJob;

it('tiene una espera por cada reintento, 510 segundos en total', function (): void {
    $job = new RetryAmqpPublishJob('maya.audit', 'a.b.c', []);

    expect($job->backoff)->toHaveCount($job->tries - 1)->and(array_sum($job->backoff))->toBe(510);
});

it('elige la conexión de cola de los reintentos', function (?string $configurada, string $porDefecto, ?string $esperada): void {
    config(['messaging.retry.connection' => $configurada, 'queue.default' => $porDefecto]);

    expect((new RetryAmqpPublishJob('maya.audit', 'a.b.c', []))->connection)->toBe($esperada);
})->with([
    'la configurada' => ['redis', 'rabbitmq', 'redis'],
    'nunca RabbitMQ' => [null, 'rabbitmq', 'database'],
    'la de la app' => [null, 'redis', null],
]);
