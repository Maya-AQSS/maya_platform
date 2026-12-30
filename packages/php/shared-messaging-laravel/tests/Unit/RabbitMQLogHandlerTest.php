<?php

declare(strict_types=1);

use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Logging\RabbitMQLogHandler;
use Maya\Messaging\Publishers\LogPublisher;
use Monolog\Level;
use Monolog\LogRecord;

enum CodigoDePrueba: string
{
    case Caducado = 'LAR-001';
}

function publicadoPorElHandler(array $context = [], string $fecha = '2026-12-28T10:00:00+00:00'): array
{
    $payload = [];
    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->once()->andReturnUsing(function ($exchange, $routingKey, $p) use (&$payload): void {
        $payload = $p;
    });

    (new RabbitMQLogHandler(new LogPublisher($broker, 'maya.logs', 'app'), ['error' => 'high']))
        ->handle(new LogRecord(new DateTimeImmutable($fecha), 'app', Level::Error, 'mensaje', $context));

    return $payload;
}

it('pasa la fecha a UTC antes de marcarla con Z', function (): void {
    expect(publicadoPorElHandler(fecha: '2026-12-28T03:31:00+01:00')['occurred_at'])->toBe('2026-12-28T02:31:00Z');
});

it('acepta un error_code que no sea texto', function (mixed $codigo, ?string $esperado): void {
    expect(publicadoPorElHandler(['error_code' => $codigo])['error_code'])->toBe($esperado);
})->with([
    'entero' => [42, '42'],
    'enum' => [CodigoDePrueba::Caducado, 'LAR-001'],
    'array' => [['a' => 1], null],
]);

it('conserva en los metadatos un error_code que no se puede pasar a texto', function (): void {
    expect(publicadoPorElHandler(['error_code' => ['a' => 1]])['metadata'])->toEqual((object) ['error_code' => ['a' => 1]]);
});

it('no lanza si el publicador falla', function (): void {
    $publicador = Mockery::mock(LogPublisher::class);
    $publicador->shouldReceive('publish')->once()->andThrow(new RuntimeException('imprevisto'));

    expect((new RabbitMQLogHandler($publicador, []))
        ->handle(new LogRecord(new DateTimeImmutable, 'app', Level::Error, 'mensaje')))->toBeFalse();
});
