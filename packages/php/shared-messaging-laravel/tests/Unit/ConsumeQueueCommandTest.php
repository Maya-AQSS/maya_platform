<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Maya\Messaging\Console\ConsumeQueueCommand;
use Maya\Messaging\Exceptions\UnrecoverableIngestionException;
use Maya\Messaging\Support\AmqpConsumer;
use Mockery as m;
use Monolog\Handler\TestHandler;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Message\AMQPMessage;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Create an OutputStyle compatible with Illuminate\Console\Command::setOutput().
 */
function makeOutputStyle(): OutputStyle
{
    return new OutputStyle(new ArrayInput([]), new NullOutput());
}

/**
 * Build a ConsumeQueueCommand subclass with injectable behavior.
 *
 * @param string           $queueName         Queue name returned by queueName().
 * @param \Throwable|null  $ingestException   If set, ingest() will throw it.
 * @param bool             &$flushCalled      Set to true when flush() is called.
 * @param array            &$ingestedPayloads Accumulates payloads passed to ingest().
 */
function makeCommand(
    string $queueName = 'test.queue',
    ?\Throwable $ingestException = null,
    bool &$flushCalled = false,
    array &$ingestedPayloads = [],
): ConsumeQueueCommand {
    return new class(
        $queueName,
        $ingestException,
        $flushCalled,
        $ingestedPayloads,
    ) extends ConsumeQueueCommand {
        protected $signature = 'test:consume {--queue=test.queue}';

        public function __construct(
            private readonly string $queueNameValue,
            private readonly ?\Throwable $ingestException,
            private bool &$flushCalledRef,
            private array &$ingestedPayloadsRef,
        ) {
            parent::__construct();
        }

        public function queueName(): string
        {
            return $this->queueNameValue;
        }

        public function ingest(array $payload, AMQPMessage $message): void
        {
            if ($this->ingestException !== null) {
                throw $this->ingestException;
            }
            $this->ingestedPayloadsRef[] = $payload;
        }

        public function flush(): void
        {
            $this->flushCalledRef = true;
        }
    };
}

/**
 * Run command->handle() with a fake AmqpConsumer that delivers one payload.
 */
function runCommandWithPayload(ConsumeQueueCommand $command, array $payload): int
{
    $consumer = m::mock(AmqpConsumer::class);
    $consumer
        ->shouldReceive('consume')
        ->once()
        ->andReturnUsing(function (string $queue, \Closure $handler) use ($payload): void {
            $handler($payload, new AMQPMessage('', ['message_id' => 'm1']));
        });

    $command->setLaravel(app());
    $command->setOutput(makeOutputStyle());

    return $command->handle($consumer);
}

/**
 * Run command->handle() with an idle consumer (no messages delivered).
 */
function runCommandIdle(ConsumeQueueCommand $command): int
{
    $consumer = m::mock(AmqpConsumer::class);
    $consumer->shouldReceive('consume')->once()->andReturn(null);

    $command->setLaravel(app());
    $command->setOutput(makeOutputStyle());

    return $command->handle($consumer);
}

afterEach(fn () => m::close());

// ---------------------------------------------------------------------------
// Tests: queueName() — hook wires queue to AmqpConsumer::consume()
// ---------------------------------------------------------------------------

it('passes queueName() return value as first argument to AmqpConsumer::consume()', function (): void {
    $consumer = m::mock(AmqpConsumer::class);
    $consumer
        ->shouldReceive('consume')
        ->once()
        ->with('custom.queue', m::type(\Closure::class))
        ->andReturn(null);

    $command = makeCommand(queueName: 'custom.queue');
    $command->setLaravel(app());
    $command->setOutput(makeOutputStyle());

    $command->handle($consumer);
});

// ---------------------------------------------------------------------------
// Tests: handle() returns SUCCESS
// ---------------------------------------------------------------------------

it('returns Command::SUCCESS after the consume loop exits', function (): void {
    $command = makeCommand();
    $exitCode = runCommandIdle($command);

    expect($exitCode)->toBe(\Illuminate\Console\Command::SUCCESS);
});

// ---------------------------------------------------------------------------
// Tests: ingest() hook — happy path, payload is forwarded
// ---------------------------------------------------------------------------

it('calls ingest() with the decoded payload on success', function (): void {
    $ingested = [];
    $command = makeCommand(ingestedPayloads: $ingested);

    runCommandWithPayload($command, ['event' => 'test', 'user_id' => 42]);

    expect($ingested)->toHaveCount(1)
        ->and($ingested[0]['event'])->toBe('test')
        ->and($ingested[0]['user_id'])->toBe(42);
});

// ---------------------------------------------------------------------------
// Tests: ACK policy — UnrecoverableIngestionException → drop (no rethrow)
// ---------------------------------------------------------------------------

it('does not rethrow UnrecoverableIngestionException (consumer ACKs = drop)', function (): void {
    $exception = new UnrecoverableIngestionException('unknown app slug');
    $command = makeCommand(ingestException: $exception);

    $exitCode = runCommandWithPayload($command, ['bad' => 'payload']);

    expect($exitCode)->toBe(\Illuminate\Console\Command::SUCCESS);
});

it('los avisos no copian los nombres de campo que no lo parecen', function (Throwable $error): void {
    config(['logging.default' => 'memoria', 'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

    try {
        runCommandWithPayload(makeCommand(ingestException: $error), ['action' => 1, 'ana@example.org' => 2]);
    } catch (RuntimeException) {
    }

    expect(Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords()[0]->context['payload_keys'])->toBe(['action', '(otros: 1)']);
})->with([
    'al descartar' => [new UnrecoverableIngestionException('falta un campo')],
    'al fallar' => [new RuntimeException('error inesperado')],
]);

it('logs a warning when dropping an UnrecoverableIngestionException', function (): void {
    Log::shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'dropping') && $context['message_id'] === 'm1';
        });
    Log::shouldReceive('error')->zeroOrMoreTimes();

    $exception = new UnrecoverableIngestionException('bad slug');
    $command = makeCommand(ingestException: $exception);

    runCommandWithPayload($command, ['bad' => 'data']);
});

// ---------------------------------------------------------------------------
// Tests: NACK policy — QueryException → rethrow so consumer NACKs
// ---------------------------------------------------------------------------

it('rethrows QueryException so AmqpConsumer NACKs and retries', function (): void {
    $qe = new QueryException('pgsql', 'SELECT 1', [], new \Exception('conn refused'));
    $command = makeCommand(ingestException: $qe);

    // Wire a consumer that verifies the rethrow happened.
    $consumer = m::mock(AmqpConsumer::class);
    $consumer
        ->shouldReceive('consume')
        ->once()
        ->andReturnUsing(function (string $queue, \Closure $handler): void {
            $raw = m::mock(AMQPMessage::class);
            try {
                $handler(['some' => 'data'], $raw);
            } catch (QueryException $e) {
                // Expected rethrow — NACK logic would kick in here in the real AmqpConsumer.
                throw $e;
            }
        });

    $command->setLaravel(app());
    $command->setOutput(makeOutputStyle());

    expect(fn () => $command->handle($consumer))->toThrow(QueryException::class);
});

it('un fallo de la base de datos no deja en el log los valores del mensaje', function (string $sqlstate, string $mensaje, string $esperado): void {
    config(['logging.default' => 'memoria', 'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
    $pdo = new PDOException("SQLSTATE[{$sqlstate}]: {$mensaje}");
    (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $sqlstate);
    $error = new QueryException('pgsql', 'insert into "audits" ("new_value") values (?)', ['99999999R'], $pdo);

    expect(fn () => runCommandWithPayload(makeCommand(ingestException: $error), ['x' => 1]))->toThrow($error);

    $registros = Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords();
    expect($registros)->toHaveCount(1)
        ->and($registros[0]->context['error'])->toBe($esperado);
})->with([
    'tabla que no existe' => ['42P01', 'Undefined table: 7 ERROR:  relation "audits" does not exist', 'SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "audits" does not exist'],
    'restricción' => ['23505', "Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"u\"\nDETAIL:  Key (dni)=(99999999R) already exists.", 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "u"'],
    'valor no válido' => ['22P02', 'Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "99999999R"', 'SQLSTATE[22P02]: Invalid text representation'],
]);

// ---------------------------------------------------------------------------
// Tests: unexpected Throwable → report() and rethrow so the message is never lost
// ---------------------------------------------------------------------------

it('relanza cualquier error inesperado para que el mensaje no se pierda', function (Throwable $error): void {
    Exceptions::fake();

    expect(fn () => runCommandWithPayload(makeCommand(ingestException: $error), ['x' => 1]))->toThrow($error);

    Exceptions::assertReported($error::class);
})->with([
    'PDOException' => [new PDOException('server closed the connection')],
    'bloqueo de caché' => [new LockTimeoutException],
    'fallo de programación' => [new TypeError('null donde iba un texto')],
]);

// ---------------------------------------------------------------------------
// Tests: flush() is called after consume loop
// ---------------------------------------------------------------------------

it('calls flush() after the consume loop exits', function (): void {
    $flushCalled = false;
    $command = makeCommand(flushCalled: $flushCalled);

    runCommandIdle($command);

    expect($flushCalled)->toBeTrue();
});

it('calls flush() even after a successful message delivery', function (): void {
    $flushCalled = false;
    $ingested = [];
    $command = makeCommand(flushCalled: $flushCalled, ingestedPayloads: $ingested);

    runCommandWithPayload($command, ['e' => 'evt']);

    expect($flushCalled)->toBeTrue();
});

it('vacía el buffer aunque el bucle termine con un error, y no lo oculta', function (): void {
    $flushCalled = false;
    $command = makeCommand(flushCalled: $flushCalled);
    $command->setLaravel(app());
    $command->setOutput(makeOutputStyle());

    $consumer = m::mock(AmqpConsumer::class);
    $consumer->shouldReceive('consume')->once()->andThrow(new AMQPConnectionClosedException('Broken pipe'));

    expect(fn () => $command->handle($consumer))->toThrow(AMQPConnectionClosedException::class)
        ->and($flushCalled)->toBeTrue();
});
