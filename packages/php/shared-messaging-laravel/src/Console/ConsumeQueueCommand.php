<?php

declare(strict_types=1);

namespace Maya\Messaging\Console;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Maya\Messaging\Exceptions\UnrecoverableIngestionException;
use Maya\Messaging\Support\AmqpConsumer;
use Maya\Messaging\Support\DatabaseError;
use Maya\Messaging\Support\MessageBody;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * Abstract base command for Maya AMQP consumers.
 *
 * Encapsulates the canonical error-classification policy used across all
 * Maya consumer workers (maya_audit, maya_logs, maya_dashboard), derived
 * from maya_logs/ConsumeLogs — the most robust implementation:
 *
 *   - {@see UnrecoverableIngestionException} → ACK/drop (no retry).
 *     Payload is malformed or semantically invalid; retrying would be
 *     pointless and would block the queue.
 *
 *   - {@see QueryException} → log error + rethrow.
 *     {@see AmqpConsumer} retries infrastructure failures without holding up the other
 *     messages; if the database rejects the data itself, the message goes to the DLQ.
 *
 *   - Any other {@see \Throwable} → log error + report() + rethrow.
 *     {@see AmqpConsumer} retries it or, if retrying is pointless, sends it to the DLQ:
 *     an unexpected failure never deletes the message.
 *
 * Subclasses must implement:
 *   - {@see queueName()}: return the AMQP queue to consume from.
 *   - {@see ingest()}: process a single decoded payload.
 *
 * Subclasses may override:
 *   - {@see flush()}: called after the consume loop exits to drain any
 *     internal write buffer (e.g. batch inserts). Default is a no-op.
 *
 * Usage in subclasses:
 *
 *     #[Signature('audit:consume {--queue=audit.ingest}')]
 *     #[Description('Consume audit events from RabbitMQ')]
 *     class ConsumeAudit extends ConsumeQueueCommand
 *     {
 *         public function queueName(): string
 *         {
 *             return (string) ($this->option('queue') ?: config('messaging.queues.audit_ingest', 'audit.ingest'));
 *         }
 *
 *         public function ingest(array $payload, AMQPMessage $message): void
 *         {
 *             $this->ingestionService->ingest($payload);
 *         }
 *     }
 */
abstract class ConsumeQueueCommand extends Command
{
    /**
     * The AMQP queue name to consume from.
     * Typically derived from a CLI option or config value.
     */
    abstract public function queueName(): string;

    /**
     * Process a single decoded AMQP payload.
     *
     * Throwing {@see UnrecoverableIngestionException} signals a bad payload
     * (will be ACKed/dropped). Any other exception keeps the message: it is
     * retried a few times and then sent to the DLQ (see {@see AmqpConsumer}).
     *
     * @param  array<string, mixed>  $payload  Decoded JSON payload.
     * @param  AMQPMessage           $message  Raw AMQP message (for headers, routing key, etc.).
     *
     * @throws UnrecoverableIngestionException  to trigger ACK/drop.
     * @throws \Throwable                       to trigger a retry or the DLQ.
     */
    abstract public function ingest(array $payload, AMQPMessage $message): void;

    /**
     * Drain any internal write buffer after the consume loop exits.
     *
     * Override in subclasses that buffer writes for batch inserts
     * (e.g. LogIngestionService). Default is a no-op.
     */
    public function flush(): void {}

    /**
     * Run the consumer loop.
     * Injected AmqpConsumer handles JSON decode, dedup, ACK/NACK, and SIGTERM.
     *
     * If the loop throws (lost connection, cache down while deduplicating), the exception
     * reaches Artisan and the command exits with an error so that the worker is restarted.
     */
    public function handle(AmqpConsumer $consumer): int
    {
        $queue = $this->queueName();
        $this->info("Consuming from queue: {$queue}");

        try {
            $consumer->consume($queue, function (array $payload, AMQPMessage $message): void {
                try {
                    $this->ingest($payload, $message);
                } catch (UnrecoverableIngestionException $e) {
                    // Validation / business-rule failure → drop so the queue stays unblocked.
                    // AmqpConsumer ACKs after the handler returns normally.
                    Log::warning(static::class . ': dropping unrecoverable message', [
                        'message_id'   => $message->has('message_id') ? $message->get('message_id') : null,
                        'error'        => $e->getMessage(),
                        'payload_keys' => MessageBody::fieldNames($payload),
                    ]);
                } catch (QueryException $e) {
                    Log::error(static::class . ': database error', [
                        'error' => DatabaseError::messageWithoutValues($e),
                    ]);
                    throw $e;
                } catch (\Throwable $e) {
                    Log::error(static::class . ': unexpected error', [
                        'error'        => DatabaseError::messageWithoutValues($e),
                        'payload_keys' => MessageBody::fieldNames($payload),
                    ]);
                    report($e);
                    throw $e;
                }
            });
        } finally {
            // Los mensajes del buffer ya están confirmados: se guardan también si el bucle lanza.
            $flushed = $this->flushOrReport();
        }

        return $flushed ? self::SUCCESS : self::FAILURE;
    }

    private function flushOrReport(): bool
    {
        try {
            $this->flush();

            return true;
        } catch (\Throwable $e) {
            Log::error(static::class.': flush() falló tras el consume loop', [
                'error' => DatabaseError::messageWithoutValues($e),
            ]);
            if (! $e instanceof QueryException) {
                report($e);
            }

            return false;
        }
    }
}
