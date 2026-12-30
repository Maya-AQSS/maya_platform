<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Jobs\RetryAmqpPublishJob;
use Maya\Messaging\Publishers\AuditPublisher;
use Mockery as m;

function makeAuditPublisher(?MessagePublisher $publisher = null): AuditPublisher
{
    $publisher ??= m::mock(MessagePublisher::class);
    return new AuditPublisher(
        publisher: $publisher,
        exchange: 'maya.audit',
    );
}

afterEach(fn () => m::close());

// ─── Payload shape ───────────────────────────────────────────────────────

it('includes occurred_at in the published payload', function () {
    $capturedPayload = null;

    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->andReturnUsing(function ($exchange, $key, $payload) use (&$capturedPayload) {
        $capturedPayload = $payload;
    });

    $ap = makeAuditPublisher($publisher);
    $ap->publish(
        applicationSlug: 'maya_test',
        entityType: 'document',
        entityId: 'doc-001',
        action: 'create',
        userId: 'user-uuid-001',
    );

    expect($capturedPayload)->toHaveKey('occurred_at');
    expect($capturedPayload['occurred_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
});

it('includes all required fields in payload', function () {
    $capturedPayload = null;

    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->andReturnUsing(function ($ex, $key, $payload) use (&$capturedPayload) {
        $capturedPayload = $payload;
    });

    makeAuditPublisher($publisher)->publish(
        applicationSlug: 'maya_auth',
        entityType: 'user',
        entityId: 'u-001',
        action: 'login',
        userId: 'operator-uuid',
        ipAddress: '127.0.0.1',
    );

    expect($capturedPayload)->toMatchArray([
        'application_slug' => 'maya_auth',
        'entity_type'      => 'user',
        'entity_id'        => 'u-001',
        'action'           => 'login',
        'user_id'          => 'operator-uuid',
        'ip_address'       => '127.0.0.1',
    ]);
});

it('omits null optional fields from payload (array_filter)', function () {
    $capturedPayload = null;

    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->andReturnUsing(function ($ex, $key, $payload) use (&$capturedPayload) {
        $capturedPayload = $payload;
    });

    makeAuditPublisher($publisher)->publish('app', 'doc', 'id', 'view', 'user-id');

    expect($capturedPayload)->not->toHaveKey('block_id');
    expect($capturedPayload)->not->toHaveKey('ip_address');
    expect($capturedPayload)->not->toHaveKey('user_agent');
    expect($capturedPayload)->not->toHaveKey('previous_value');
    expect($capturedPayload)->not->toHaveKey('new_value');
    // occurred_at must always be present
    expect($capturedPayload)->toHaveKey('occurred_at');
});

it('uses correct routing key: slug.entity.action', function () {
    $capturedKey = null;

    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->andReturnUsing(function ($ex, $key) use (&$capturedKey) {
        $capturedKey = $key;
    });

    makeAuditPublisher($publisher)->publish('maya-dms', 'document', 'doc-1', 'delete', 'user-1');

    expect($capturedKey)->toBe('maya-dms.document.delete');
});

// ─── Fallback ────────────────────────────────────────────────────────────

it('encola el mismo mensaje cuando no se puede publicar, y el reintento lo publica', function () {
    Queue::fake();

    $envios = [];
    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->twice()->andReturnUsing(function (...$args) use (&$envios) {
        $envios[] = $args;
        if (count($envios) === 1) {
            throw new RuntimeException('AMQP down');
        }
    });

    Log::shouldReceive('warning')->once()->with('audit.publish_failed', m::type('array'));

    makeAuditPublisher($publisher)->publish('app', 'entity', 'id', 'action', 'user', newValue: ['título' => 'Acta']);

    Queue::assertPushed(RetryAmqpPublishJob::class, 1);
    Queue::pushed(RetryAmqpPublishJob::class)->first()->handle($publisher);

    [$primero, $reintento] = $envios;
    expect($primero[0])->toBe('maya.audit')
        ->and($primero[1])->toBe('app.entity.action')
        ->and($primero[3]['message_id'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and(json_encode($reintento))->toBe(json_encode($primero));
});

it('deja constancia del evento perdido, sin sus valores, si la cola también falla', function () {
    config([
        'queue.default' => 'database',
        'database.default' => 'sqlite',
        'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->andThrow(new RuntimeException('AMQP down'));

    $perdido = null;
    Log::shouldReceive('warning')->once();
    Log::shouldReceive('critical')->once()->andReturnUsing(function (string $mensaje, array $contexto) use (&$perdido) {
        $perdido = [$mensaje, $contexto];
    });

    makeAuditPublisher($publisher)->publish(
        'maya-dms', 'document', '42', 'updated', 'u1',
        previousValue: ['titulo' => 'VALOR ANTERIOR'],
        newValue: ['titulo' => 'VALOR NUEVO', 'estado' => 'publicado'],
    );

    expect($perdido[0])->toBe('amqp.queue_fallback_failed')
        ->and($perdido[1])->toMatchArray([
            'routing_key' => 'maya-dms.document.updated',
            'entity_type' => 'document',
            'entity_id' => '42',
            'action' => 'updated',
            'user_id' => 'u1',
            'changed_fields' => ['titulo', 'estado'],
        ])
        ->and($perdido[1])->toHaveKeys(['occurred_at', 'message_id'])
        ->and(json_encode($perdido[1]))->not->toContain('VALOR');
});

// ─── Zona horaria ────────────────────────────────────────────────────────

it('avisa una vez de una zona horaria no válida y usa UTC', function () {
    config(['messaging.audit_timestamp_timezone' => 'Europa/Madriz']);
    $fechas = [];
    $publisher = m::mock(MessagePublisher::class);
    $publisher->shouldReceive('publish')->andReturnUsing(function (...$args) use (&$fechas) {
        $fechas[] = $args[2]['occurred_at'];
    });
    Log::shouldReceive('warning')->once()->with('audit.invalid_timezone', m::on(fn ($c) => $c['timezone'] === 'Europa/Madriz'));

    $audit = makeAuditPublisher($publisher);
    $audit->publish('app', 'entity', 'id', 'action', 'user');
    $audit->publish('app', 'entity', 'id', 'action', 'user');

    expect($fechas)->toHaveCount(2)->each->toEndWith('Z');
});
