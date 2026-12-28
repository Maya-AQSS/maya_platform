<?php

namespace Maya\Messaging\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

/**
 * Reusable AMQP consumer loop.
 *
 * Handles boilerplate for every Maya consumer command:
 *   - idempotency dedup by message_id (Redis cache, 24h TTL)
 *   - JSON decoding + schema-agnostic delivery to the user callback
 *   - ACK on success, NACK(requeue=true) up to maxRetries, then NACK(requeue=false) → DLQ
 *   - errores que se repetirían igual (código o datos: {@see \Error}, {@see \LogicException}) y
 *     mensajes que no son un objeto JSON → DLQ sin reintentar
 *   - graceful shutdown on SIGTERM/SIGINT
 *
 * Los avisos van a {@see LocalLog}: el consumidor de `logs.ingest` no puede contar sus fallos
 * publicando más logs.
 */
class AmqpConsumer
{
    private bool $stopRequested = false;

    /** @var array<string, int> fallos de cada mensaje en este proceso */
    private array $failures = [];

    /**
     * @param  list<int>  $retryDelays  segundos de espera antes de reencolar tras el fallo 1, 2, 3…
     *                                  (el último se repite); dan tiempo a que vuelva la BD
     */
    public function __construct(
        private readonly AmqpConnectionFactory $factory,
        private readonly int $prefetch = 50,
        private readonly int $maxRetries = 3,
        private readonly int $dedupTtlSeconds = 86400,
        private readonly array $retryDelays = [5, 15, 30],
    ) {}

    /**
     * @param Closure(array $payload, AMQPMessage $raw): void $handler
     *        Should throw on failure; return for success.
     *
     * @throws AMQPRuntimeException if the connection is lost: the caller must exit with an error so
     *         that the process gets restarted
     */
    public function consume(string $queue, Closure $handler, ?Closure $shouldStop = null): void
    {
        $channel = $this->factory->connection()->channel();
        $channel->basic_qos(null, $this->prefetch, null);

        $callback = function (AMQPMessage $message) use ($handler): void {
            $messageId = $message->has('message_id') ? $message->get('message_id') : null;

            if ($messageId !== null && $this->alreadyProcessed($messageId)) {
                $message->ack();
                return;
            }

            try {
                $payload = json_decode($message->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($payload)) {
                    throw new \UnexpectedValueException('Payload is not a JSON object');
                }
            } catch (Throwable $e) {
                LocalLog::write('error', 'Invalid JSON in AMQP payload, sending to DLQ', [
                    'message_id' => $messageId,
                    'body_preview' => mb_substr($message->getBody(), 0, 256),
                    'error' => $e->getMessage(),
                ]);
                $message->nack(false);
                return;
            }

            $failuresKey = $messageId ?? sha1($message->getBody());

            try {
                $handler($payload, $message);
            } catch (Throwable $e) {
                $this->handleFailure($message, $messageId, $failuresKey, $e);
                return;
            }

            unset($this->failures[$failuresKey]);
            if ($messageId !== null) {
                $this->markProcessed($messageId);
            }
            $message->ack();
        };

        $channel->basic_consume(
            queue: $queue,
            consumer_tag: '',
            no_local: false,
            no_ack: false,
            exclusive: false,
            nowait: false,
            callback: $callback,
        );

        $this->installSignalHandlers();

        while ($channel->is_consuming()) {
            if ($this->stopRequested || ($shouldStop !== null && $shouldStop())) {
                break;
            }
            try {
                $channel->wait(null, false, 5);
            } catch (AMQPTimeoutException $e) {
                // No message arrived within the 5s window — that's normal,
                // continue the loop so signal handlers and shouldStop get
                // a chance to run between waits.
                continue;
            } catch (AMQPRuntimeException $e) {
                LocalLog::write('error', 'AMQP connection lost, stopping consumer', [
                    'queue' => $queue,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        $channel->close();
    }

    private function alreadyProcessed(string $messageId): bool
    {
        return (bool) Cache::has($this->dedupKey($messageId));
    }

    private function markProcessed(string $messageId): void
    {
        try {
            Cache::put($this->dedupKey($messageId), 1, $this->dedupTtlSeconds);
        } catch (Throwable $e) {
            // El mensaje ya está procesado: reintentarlo por esto lo duplicaría.
            LocalLog::write('warning', 'Could not mark AMQP message as processed', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function dedupKey(string $messageId): string
    {
        return "messaging:seen:{$messageId}";
    }

    private function handleFailure(AMQPMessage $message, ?string $messageId, string $failuresKey, Throwable $e): void
    {
        $failures = max($this->failures[$failuresKey] ?? 0, $this->redeliveries($message));
        $retryable = !$e instanceof \Error && !$e instanceof \LogicException;

        $context = [
            'message_id' => $messageId,
            'retries' => $failures,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ];

        if (!$retryable || $failures >= $this->maxRetries) {
            unset($this->failures[$failuresKey]);
            LocalLog::write('error', 'Consumer handler failed, sending message to DLQ', $context);
            $message->nack(false);
            return;
        }

        $this->failures[$failuresKey] = $failures + 1;
        $delay = $this->retryDelays[min($failures, count($this->retryDelays) - 1)] ?? 0;
        LocalLog::write('warning', 'Consumer handler failed, requeueing', $context + ['wait_seconds' => $delay]);

        Sleep::for($delay)->seconds();
        $message->nack(true);
    }

    /**
     * Veces que el broker ya había entregado el mensaje. `x-delivery-count` solo existe en las
     * colas quorum, y `x-death` no crece al reencolar: por eso se cuenta además en memoria.
     */
    private function redeliveries(AMQPMessage $message): int
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];

        return max(
            (int) ($headers['x-delivery-count'] ?? 0),
            (int) array_sum(array_column($headers['x-death'] ?? [], 'count')),
        );
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->stopRequested = true; });
        pcntl_signal(SIGINT, function () { $this->stopRequested = true; });
    }
}
