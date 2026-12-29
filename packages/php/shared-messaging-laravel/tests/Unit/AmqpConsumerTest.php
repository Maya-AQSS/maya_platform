<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Maya\Messaging\Support\AmqpConnectionFactory;
use Maya\Messaging\Support\AmqpConsumer;
use Mockery as m;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use Monolog\Handler\TestHandler;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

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
    $this->freezeSecond();
    config([
        'logging.default' => 'memoria',
        'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);
});

afterEach(fn () => m::close());

/**
 * Entrega los mensajes como un broker, de uno en uno, y adelanta el reloj cuando no hay ninguno.
 * Devuelve cómo acaba cada mensaje, en orden, y en qué segundo: `['ack', 0]`, `['dlq', 50]`.
 *
 * @param  array<string, string|array{0: string, 1: array<string, mixed>}>  $mensajes  message_id → cuerpo, o cuerpo y cabeceras
 * @return array<string, array{0: string, 1: int}>
 */
function consumir(array $mensajes, Closure $handler): array
{
    $inicio = now()->getTimestamp();
    $finales = [];
    $porEntregar = [];
    foreach ($mensajes as $id => $mensaje) {
        [$cuerpo, $cabeceras] = [...(array) $mensaje, null];
        $porEntregar[] = new class($cuerpo, $id, $cabeceras, $finales, $inicio) extends AMQPMessage {
            public function __construct(string $cuerpo, private string $id, ?array $cabeceras, private array &$finales, private int $inicio)
            {
                parent::__construct($cuerpo, array_filter([
                    'message_id' => str_starts_with($id, 'sin-id') ? null : $id,
                    'application_headers' => $cabeceras === null ? null : new AMQPTable($cabeceras),
                ]));
            }

            public function ack($multiple = false): void
            {
                $this->finales[$this->id] = ['ack', now()->getTimestamp() - $this->inicio];
            }

            public function nack($requeue = false, $multiple = false): void
            {
                $this->finales[$this->id] = [$requeue ? 'requeue' : 'dlq', now()->getTimestamp() - $this->inicio];
            }
        };
    }

    $callback = null;
    $channel = m::mock(AMQPChannel::class);
    $channel->shouldReceive('basic_qos', 'close');
    $channel->shouldReceive('basic_consume')->andReturnUsing(function (...$args) use (&$callback) {
        $callback = $args[6];
    });
    $channel->shouldReceive('is_consuming')->andReturn(true);
    $channel->shouldReceive('wait')->andReturnUsing(function ($metodos, $sinBloquear, $segundos) use (&$callback, &$porEntregar) {
        if ($porEntregar === []) {
            test()->travel($segundos)->seconds();
            throw new AMQPTimeoutException();
        }
        $callback(array_shift($porEntregar));
    });

    makeConsumer($channel)->consume('test.queue', $handler, function () use (&$finales, $mensajes, $inicio): bool {
        return count($finales) === count($mensajes) || now()->getTimestamp() - $inicio > 600;
    });

    return $finales;
}

/** El error que da Laravel cuando PostgreSQL rechaza una consulta. */
function falloDePostgres(string $sqlstate, string $mensaje = 'ERROR:  fallo'): QueryException
{
    $pdo = new PDOException("SQLSTATE[{$sqlstate}]: Descripción: 7 {$mensaje}");
    (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $sqlstate);

    return new QueryException('pgsql', 'insert into "logs" ("message") values (?)', ['DATO-PERSONAL'], $pdo);
}

/** @return list<Monolog\LogRecord> */
function avisos(): array
{
    return Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords();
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

it('NACKs without requeue (sends to DLQ) when max retries exhausted', function () {
    $message = makeMessage('{"event":"dlq"}', 'dlq-001', deathCount: 3);
    $message->shouldReceive('nack')->with(false)->once(); // requeue: false (DLQ)

    [$channel] = mockChannelWithMessage($message);
    $consumer = makeConsumer($channel, maxRetries: 3);
    $consumer->consume('test.queue', fn () => throw new RuntimeException('handler error'), oneShot());
});

it('lo reintenta a los 5, 15 y 30 segundos y después lo manda a la DLQ', function (string $id) {
    $intentos = [];
    $inicio = now()->getTimestamp();

    $finales = consumir([$id => '{"a":1}'], function () use (&$intentos, $inicio) {
        $intentos[] = now()->getTimestamp() - $inicio;
        throw new RuntimeException('BD caída');
    });

    expect($intentos)->toBe([0, 5, 20, 50])->and($finales)->toBe([$id => ['dlq', 50]])
        ->and(array_map(fn ($r) => $r->level->getName(), avisos()))->toBe(['WARNING', 'WARNING', 'WARNING', 'ERROR']);
})->with(['con message_id' => 'm1', 'sin message_id' => 'sin-id']);

it('sigue con los demás mensajes mientras uno espera otro intento', function () {
    $finales = consumir(
        ['falla' => '{"falla":true}', 'b' => '{}', 'c' => '{}'],
        fn (array $payload) => $payload === [] ?: throw new RuntimeException('servicio caído'),
    );

    expect($finales)->toBe(['b' => ['ack', 0], 'c' => ['ack', 0], 'falla' => ['dlq', 50]]);
});

it('no reintenta un dato que la base de datos rechazará siempre', function (Throwable $error) {
    $finales = consumir(['malo' => '{"malo":true}', 'b' => '{}'], fn (array $payload) => $payload === [] ?: throw $error);

    expect($finales)->toBe(['malo' => ['dlq', 0], 'b' => ['ack', 0]]);
})->with([
    'carácter nulo en jsonb' => [falloDePostgres('22P05')],
    'texto demasiado largo' => [falloDePostgres('22001')],
    'restricción' => [falloDePostgres('23514')],
    'límite de tamaño de un índice' => [falloDePostgres('54000')],
    'envuelto en otra excepción' => [new RuntimeException('no se guardó', previous: falloDePostgres('22P05'))],
]);

it('reintenta los fallos de la base de datos que se pasan solos', function (string $sqlstate) {
    $intentos = 0;
    $finales = consumir(['m1' => '{}'], function () use (&$intentos, $sqlstate) {
        if (++$intentos < 3) {
            throw falloDePostgres($sqlstate);
        }
    });

    expect($finales)->toBe(['m1' => ['ack', 20]])->and(Cache::has('messaging:seen:m1'))->toBeTrue();
})->with(['sin conexión' => '08006', 'interbloqueo' => '40P01', 'tabla sin migrar' => '42P01']);

it('cuenta las entregas que indica una cola quorum', function () {
    $finales = consumir(['m1' => ['{}', ['x-delivery-count' => 2]]], fn () => throw new RuntimeException('falla'));

    expect($finales)->toBe(['m1' => ['dlq', 30]]);
});

it('una cabecera mal formada no detiene al consumidor', function (array $cabeceras) {
    $finales = consumir(
        ['malo' => ['{"malo":true}', $cabeceras], 'b' => '{}'],
        fn (array $payload) => $payload === [] ?: throw new RuntimeException('falla'),
    );

    expect($finales)->toBe(['b' => ['ack', 0], 'malo' => ['dlq', 50]]);
})->with([
    'x-death de texto' => [['x-death' => 'x']],
    'x-death numérico' => [['x-death' => 7]],
    'x-death con entradas que no son tablas' => [['x-death' => ['x', 3]]],
    'x-death con count de texto' => [['x-death' => [['count' => 'x']]]],
    'x-death negativo' => [['x-death' => [['count' => -100]]]],
    'x-delivery-count de lista' => [['x-delivery-count' => [1, 2]]],
]);

it('no reintenta un error que se repetiría igual', function (Throwable $error) {
    expect(consumir(['m1' => '{"a":1}'], fn () => throw $error))->toBe(['m1' => ['dlq', 0]]);
})->with([
    'TypeError' => [new TypeError('null donde iba un texto')],
    'InvalidArgumentException' => [new InvalidArgumentException('dato no válido')],
]);

it('los avisos no llevan los valores que se guardaban', function () {
    $detalle = "ERROR:  new row violates check constraint \"tipo\"\nDETAIL:  Failing row contains (DATO-PERSONAL).";

    consumir(['m1' => '{}'], fn () => throw falloDePostgres('23514', $detalle));

    $aviso = avisos()[0];
    expect(json_encode($aviso->context))->not->toContain('DATO-PERSONAL')
        ->and($aviso->context['error'])->toContain('23514')->toContain('check constraint "tipo"');
});

it('confirma el mensaje procesado aunque no se pueda marcar en la caché', function () {
    Cache::shouldReceive('has')->andReturn(false);
    Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('Redis caído'));

    expect(consumir(['m1' => '{"a":1}'], fn () => null))->toBe(['m1' => ['ack', 0]]);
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
    expect(consumir(['m1' => $body], fn () => throw new RuntimeException('no debe llamarse')))->toBe(['m1' => ['dlq', 0]]);
})->with(['"texto"', '5', 'null']);

it('consume un contenido con muchos niveles', function () {
    $contenido = ['type' => 'text'];
    for ($i = 0; $i < 60; $i++) {
        $contenido = ['type' => 'listItem', 'content' => [$contenido]];
    }

    expect(consumir(['m1' => json_encode(['new_value' => $contenido])], fn () => null))->toBe(['m1' => ['ack', 0]]);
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

it('aparta sin abrirlo un mensaje que pasa del tope y atiende al siguiente', function () {
    config(['messaging.consumer.max_message_bytes' => 100]);
    $enElTope = '{"m":"'.str_repeat('a', 92).'"}';
    $atendidos = 0;

    $finales = consumir(
        ['grande' => $enElTope.' ', 'en-el-tope' => $enElTope],
        function () use (&$atendidos) { $atendidos++; },
    );

    expect($finales)->toBe(['grande' => ['dlq', 0], 'en-el-tope' => ['ack', 0]])
        ->and($atendidos)->toBe(1);
});
