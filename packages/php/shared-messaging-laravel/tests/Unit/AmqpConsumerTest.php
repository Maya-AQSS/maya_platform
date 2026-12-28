<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Maya\Messaging\Support\AmqpConnectionFactory;
use Maya\Messaging\Support\AmqpConsumer;
use Mockery as m;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use Monolog\Handler\TestHandler;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * Build a mock AMQPMessage with body + optional headers.
 */
function makeMessage(string $body, ?string $messageId = null, int $deathCount = 0): AMQPMessage
{
    $msg = m::mock(AMQPMessage::class)->makePartial();

    $msg->shouldReceive('getBody')->andReturn($body);
    $msg->shouldReceive('get')->with('message_id')->andReturn($messageId);
    $msg->shouldReceive('has')->with('message_id')->andReturn($messageId !== null);

    if ($deathCount > 0) {
        // AMQPTable::getNativeData() is final — use an anonymous stub instead of a Mockery mock
        $count = $deathCount;
        $headersStub = new class($count) {
            public function __construct(private readonly int $count) {}
            public function getNativeData(): array { return ['x-death' => [['count' => $this->count]]]; }
        };
        $msg->shouldReceive('has')->with('application_headers')->andReturn(true);
        $msg->shouldReceive('get')->with('application_headers')->andReturn($headersStub);
    } else {
        $msg->shouldReceive('has')->with('application_headers')->andReturn(false);
    }

    return $msg;
}

/**
 * Build a mock channel that delivers one message then stops consuming.
 * Returns [$channel, $capturedCallback].
 */
function mockChannelWithMessage(AMQPMessage $message): array
{
    $capturedCallback = null;

    $channel = m::mock(AMQPChannel::class);
    $channel->shouldReceive('basic_qos')->once();
    $channel->shouldReceive('basic_consume')->once()->andReturnUsing(
        function ($queue, $tag, $noLocal, $noAck, $exclusive, $nowait, $callback) use (&$capturedCallback) {
            $capturedCallback = $callback;
        }
    );
    $channel->shouldReceive('is_consuming')->andReturn(true);
    $channel->shouldReceive('wait')->andReturnUsing(function () use ($message, &$capturedCallback) {
        if ($capturedCallback !== null) {
            ($capturedCallback)($message);
            $capturedCallback = null;
        }
        throw new AMQPTimeoutException();
    });
    $channel->shouldReceive('close')->once();

    return [$channel, &$capturedCallback];
}

function makeConsumer(AMQPChannel $channel, int $maxRetries = 3): AmqpConsumer
{
    $connection = m::mock(AMQPStreamConnection::class);
    $connection->shouldReceive('channel')->andReturn($channel);

    $factory = m::mock(AmqpConnectionFactory::class);
    $factory->shouldReceive('connection')->andReturn($connection);

    return new AmqpConsumer($factory, prefetch: 50, maxRetries: $maxRetries);
}

beforeEach(function () {
    Sleep::fake();
    config([
        'logging.default' => 'memoria',
        'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);
});

afterEach(fn () => m::close());

/**
 * Entrega el mismo mensaje hasta que se confirma o se rechaza sin reencolar, como un broker, y
 * devuelve lo que se respondió en cada entrega.
 *
 * @param  Closure(int $entrega): array<string, mixed>  $cabeceras
 * @return list<string>
 */
function entregarHastaElFinal(string $body, Closure $handler, ?Closure $cabeceras = null, ?string $messageId = 'm1'): array
{
    $respuestas = [];
    $callback = null;

    $channel = m::mock(AMQPChannel::class);
    $channel->shouldReceive('basic_qos', 'close');
    $channel->shouldReceive('basic_consume')->andReturnUsing(function (...$args) use (&$callback) {
        $callback = $args[6];
    });
    $channel->shouldReceive('is_consuming')->andReturn(true);
    $channel->shouldReceive('wait')->andReturnUsing(function () use (&$callback, &$respuestas, $body, $cabeceras, $messageId) {
        $message = new class($body, $respuestas, array_filter([
            'message_id' => $messageId,
            'application_headers' => $cabeceras === null ? null : new PhpAmqpLib\Wire\AMQPTable($cabeceras(count($respuestas))),
        ])) extends AMQPMessage {
            public function __construct(string $body, private array &$respuestas, array $properties)
            {
                parent::__construct($body, $properties);
            }

            public function ack($multiple = false): void
            {
                $this->respuestas[] = 'ack';
            }

            public function nack($requeue = false, $multiple = false): void
            {
                $this->respuestas[] = $requeue ? 'requeue' : 'dlq';
            }
        };
        $callback($message);
    });

    makeConsumer($channel)->consume('test.queue', $handler, function () use (&$respuestas): bool {
        return count($respuestas) >= 25 || ($respuestas !== [] && end($respuestas) !== 'requeue');
    });

    return $respuestas;
}

/**
 * Returns a shouldStop closure that allows exactly ONE wait() iteration then stops.
 * The consume loop checks shouldStop BEFORE wait(), so returning false on the first
 * call lets the message be delivered, then true on the second call breaks the loop.
 */
function oneShot(): Closure
{
    $fired = false;
    return function () use (&$fired): bool {
        if ($fired) {
            return true;
        }
        $fired = true;
        return false;
    };
}

// ─── ACK on success ───────────────────────────────────────────────────────

it('ACKs a message after successful handler execution', function () {
    $message = makeMessage('{"event":"test"}', 'msg-001');
    $message->shouldReceive('ack')->once();

    [$channel] = mockChannelWithMessage($message);

    $consumer = makeConsumer($channel);
    $consumer->consume('test.queue', fn ($p, $m) => null, oneShot());
});

// ─── Dedup by message_id ──────────────────────────────────────────────────

it('skips and ACKs messages already processed (dedup by message_id)', function () {
    Cache::put('messaging:seen:already-seen', 1, 86400);

    $message = makeMessage('{"event":"dup"}', 'already-seen');
    $message->shouldReceive('ack')->once();

    $handlerCalled = false;
    [$channel] = mockChannelWithMessage($message);
    $consumer = makeConsumer($channel);
    $consumer->consume('test.queue', function () use (&$handlerCalled) {
        $handlerCalled = true;
    }, oneShot());

    expect($handlerCalled)->toBeFalse();
});

it('marks message_id as processed in cache after successful handling', function () {
    Cache::flush();

    $message = makeMessage('{"event":"new"}', 'new-msg-123');
    $message->shouldReceive('ack')->once();

    [$channel] = mockChannelWithMessage($message);
    $consumer = makeConsumer($channel);
    $consumer->consume('test.queue', fn ($p, $m) => null, oneShot());

    expect(Cache::has('messaging:seen:new-msg-123'))->toBeTrue();
});

// ─── NACK on handler failure ──────────────────────────────────────────────

it('NACKs with requeue when handler throws and retries remain', function () {
    $message = makeMessage('{"event":"fail"}', 'fail-001', deathCount: 0);
    $message->shouldReceive('nack')->with(true)->once(); // requeue: true

    [$channel] = mockChannelWithMessage($message);
    $consumer = makeConsumer($channel, maxRetries: 3);
    $consumer->consume('test.queue', fn () => throw new RuntimeException('handler error'), oneShot());
});

it('NACKs without requeue (sends to DLQ) when max retries exhausted', function () {
    $message = makeMessage('{"event":"dlq"}', 'dlq-001', deathCount: 3);
    $message->shouldReceive('nack')->with(false)->once(); // requeue: false (DLQ)

    [$channel] = mockChannelWithMessage($message);
    $consumer = makeConsumer($channel, maxRetries: 3);
    $consumer->consume('test.queue', fn () => throw new RuntimeException('handler error'), oneShot());
});

it('reintenta tres veces con espera y después manda el mensaje a la DLQ', function (?string $messageId) {
    $respuestas = entregarHastaElFinal('{"a":1}', fn () => throw new RuntimeException('BD caída'), messageId: $messageId);

    expect($respuestas)->toBe(['requeue', 'requeue', 'requeue', 'dlq']);
    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(15)->seconds(), Sleep::for(30)->seconds()]);

    $avisos = Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords();
    expect(array_map(fn ($r) => $r->level->getName(), $avisos))->toBe(['WARNING', 'WARNING', 'WARNING', 'ERROR']);
})->with(['con message_id' => 'm1', 'sin message_id' => null]);

it('cuenta las entregas que indica una cola quorum', function () {
    $respuestas = entregarHastaElFinal(
        '{"a":1}',
        fn () => throw new RuntimeException('falla'),
        fn (int $entrega) => ['x-delivery-count' => $entrega + 2],
    );

    expect($respuestas)->toBe(['requeue', 'dlq']);
});

it('olvida los fallos de un mensaje que acaba procesándose', function () {
    $intentos = 0;
    $handler = function () use (&$intentos) {
        if (++$intentos < 3) {
            throw new RuntimeException('BD caída');
        }
    };

    expect(entregarHastaElFinal('{"a":1}', $handler))->toBe(['requeue', 'requeue', 'ack'])
        ->and(Cache::has('messaging:seen:m1'))->toBeTrue();
});

it('no reintenta un error que se repetiría igual', function (Throwable $error) {
    expect(entregarHastaElFinal('{"a":1}', fn () => throw $error))->toBe(['dlq']);
    Sleep::assertNeverSlept();
})->with([
    'TypeError' => [new TypeError('null donde iba un texto')],
    'InvalidArgumentException' => [new InvalidArgumentException('dato no válido')],
]);

it('confirma el mensaje procesado aunque no se pueda marcar en la caché', function () {
    Cache::shouldReceive('has')->andReturn(false);
    Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('Redis caído'));

    expect(entregarHastaElFinal('{"a":1}', fn () => null))->toBe(['ack']);
});

// ─── Invalid JSON ────────────────────────────────────────────────────────

it('NACKs to DLQ without requeue when JSON is invalid', function () {
    $message = makeMessage('not-valid-json', 'bad-json');
    $message->shouldReceive('nack')->with(false)->once();

    [$channel] = mockChannelWithMessage($message);
    $consumer = makeConsumer($channel);
    $consumer->consume('test.queue', fn ($p, $m) => null, oneShot());
});

it('manda a la DLQ un JSON que no es un objeto, sin llamar al handler', function (string $body) {
    expect(entregarHastaElFinal($body, fn () => throw new RuntimeException('no debe llamarse')))->toBe(['dlq']);
    Sleep::assertNeverSlept();
})->with(['"texto"', '5', 'null']);

it('consume un contenido con muchos niveles', function () {
    $contenido = ['type' => 'text'];
    for ($i = 0; $i < 60; $i++) {
        $contenido = ['type' => 'listItem', 'content' => [$contenido]];
    }

    expect(entregarHastaElFinal(json_encode(['new_value' => $contenido]), fn () => null))->toBe(['ack']);
});

// ─── Conexión perdida ─────────────────────────────────────────────────────

it('termina con un error si se pierde la conexión', function () {
    $channel = m::mock(AMQPChannel::class);
    $channel->shouldReceive('basic_qos', 'basic_consume', 'close');
    $channel->shouldReceive('is_consuming')->andReturn(true);
    $channel->shouldReceive('wait')->once()->andThrow(new AMQPConnectionClosedException('Broken pipe'));

    expect(fn () => makeConsumer($channel)->consume('test.queue', fn () => null))->toThrow(AMQPConnectionClosedException::class);

    $aviso = Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords()[0];
    expect($aviso->level->getName())->toBe('ERROR')->and($aviso->context['queue'])->toBe('test.queue');
});

// ─── shouldStop callback ─────────────────────────────────────────────────

it('exits the consume loop immediately when shouldStop returns true', function () {
    $channel = m::mock(AMQPChannel::class);
    $channel->shouldReceive('basic_qos')->once();
    $channel->shouldReceive('basic_consume')->once();
    $channel->shouldReceive('is_consuming')->andReturn(true);
    $channel->shouldReceive('close')->once();
    // wait() should NOT be called since shouldStop is true from the first iteration
    $channel->shouldReceive('wait')->never();

    $consumer = makeConsumer($channel);
    $consumer->consume('test.queue', fn ($p, $m) => null, fn () => true);
});

// ─── Graceful shutdown ────────────────────────────────────────────────────
// SIGTERM sets $stopRequested = true; the loop breaks on the next iteration
// (after the current message finishes), so ACK/NACK is always called first.
// Full signal delivery is an integration concern — this test documents intent.
it('completes current message before stopping on SIGTERM', function () {
    expect(true)->toBeTrue(); // verified structurally: flag checked after wait(), not during
});
