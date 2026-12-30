<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Publishers\AuditPublisher;
use Maya\Messaging\Publishers\RabbitMQPublisher;
use Maya\Messaging\Support\AmqpConnectionFactory;
use PhpAmqpLib\Channel\AMQPChannel;

const AGENTE_NO_UTF8 = "Mozilla/5.0 \xB1";

it('publica la auditoría aunque un dato no sea UTF-8', function (): void {
    $cuerpo = null;
    $canal = Mockery::mock(AMQPChannel::class)->shouldIgnoreMissing();
    $canal->shouldReceive('basic_publish')->once()->andReturnUsing(function (...$args) use (&$cuerpo): void {
        $cuerpo = json_decode($args[0]->getBody(), true, flags: JSON_THROW_ON_ERROR);
    });
    $factory = Mockery::mock(AmqpConnectionFactory::class);
    $factory->shouldReceive('getPublisherChannel')->andReturn($canal);
    $factory->shouldReceive('user')->andReturn('guest');

    (new AuditPublisher(new RabbitMQPublisher($factory, 'app'), 'maya.audit'))
        ->publish('maya-dms', 'document', '1', 'delete', 'u1', userAgent: AGENTE_NO_UTF8);

    expect($cuerpo['user_agent'])->toBe("Mozilla/5.0 \u{FFFD}")->and($cuerpo['entity_id'])->toBe('1');
});

it('encola el reintento aunque un dato no sea UTF-8, y al publicarlo el mensaje es el mismo', function (): void {
    config([
        'queue.default' => 'database',
        'database.default' => 'sqlite',
        'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    (require __DIR__ . '/../../database/migrations/2026_05_07_000000_create_messaging_jobs_table.php')->up();

    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->once()->andThrow(new RuntimeException('broker caído'));
    (new AuditPublisher($broker, 'maya.audit'))->publish(
        'maya-dms', 'document', '1', 'delete', 'u1',
        previousValue: ['vacio' => (object) [], 'lista' => [], 'ratio' => 1.5],
        userAgent: AGENTE_NO_UTF8,
    );

    expect(DB::table('jobs')->count())->toBe(1);

    $publicado = null;
    $broker->shouldReceive('publish')->once()->andReturnUsing(function (...$args) use (&$publicado): void {
        $publicado = json_encode($args[2], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    });
    unserialize(json_decode(DB::table('jobs')->value('payload'))->data->command)->handle($broker);

    expect($publicado)->toContain("Mozilla/5.0 \u{FFFD}")
        ->toContain('"previous_value":{"vacio":{},"lista":[],"ratio":1.5}');
});
