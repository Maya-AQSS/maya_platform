<?php

namespace Maya\Messaging\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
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
 *   - ACK on success; on failure up to maxRetries more attempts, then NACK(requeue=false) → DLQ
 *   - errores que se repetirían igual (código o datos: {@see \Error}, {@see \LogicException},
 *     {@see DatabaseError::isCausedByData()}) y mensajes que no son un objeto JSON → DLQ sin
 *     reintentar
 *   - graceful shutdown on SIGTERM/SIGINT
 *
 * Un mensaje que espera otro intento se queda sin confirmar en este proceso y los demás siguen
 * entrando. Ocupa un hueco del prefetch: si falla todo (BD caída), el consumo se frena solo.
 * Si el proceso termina antes, el broker lo vuelve a entregar.
 *
 * Los avisos van a {@see LocalLog}: el consumidor de `logs.ingest` no puede contar sus fallos
 * publicando más logs.
 */
class AmqpConsumer
{
    private bool $stopRequested = false;

    /** @var list<array{message: AMQPMessage, failures: int, retryAt: int}> */
    private array $waiting = [];

    /**
     * @param  list<int>  $retryDelays  segundos de espera antes de otro intento tras el fallo 1, 2,
     *                                  3… (el último se repite); dan tiempo a que vuelva la BD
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
        $this->waiting = [];
        $channel = $this->factory->connection()->channel();
        $channel->basic_qos(null, $this->prefetch, null);

        $channel->basic_consume(
            queue: $queue,
            consumer_tag: '',
            no_local: false,
            no_ack: false,
            exclusive: false,
            nowait: false,
            callback: fn (AMQPMessage $message) => $this->process($message, $handler),
        );

        $this->installSignalHandlers();

        while ($channel->is_consuming()) {
            if ($this->stopRequested || ($shouldStop !== null && $shouldStop())) {
                break;
            }
            try {
                $this->retryDue($handler);
                $channel->wait(null, false, $this->waitSeconds());
            } catch (AMQPTimeoutException $e) {
                // No message arrived within the window — that's normal,
                // continue the loop so signal handlers, shouldStop and
                // pending retries get a chance to run between waits.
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

    /**
     * @param  int  $failures  intentos fallidos de este mensaje en este proceso
     */
    private function process(AMQPMessage $message, Closure $handler, int $failures = 0): void
    {
        $messageId = $message->has('message_id') ? $message->get('message_id') : null;

        if ($messageId !== null && $this->alreadyProcessed($messageId)) {
            $message->ack();
            return;
        }

        // Antes de abrirlo: un JSON ocupa en memoria muchas veces su tamaño, y si agota la del proceso
        // se lleva por delante los demás mensajes que tenía repartidos.
        $bytes = strlen($message->getBody());
        $maxBytes = (int) config('messaging.consumer.max_message_bytes', 1_048_576);
        if ($bytes > $maxBytes) {
            LocalLog::write('error', 'AMQP message too large, sending to DLQ', [
                'message_id' => $messageId,
                'body_bytes' => $bytes,
                'max_bytes' => $maxBytes,
            ]);
            $message->nack(false);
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
                'body_bytes' => $bytes,
                'error' => $e->getMessage(),
            ]);
            $message->nack(false);
            return;
        }

        try {
            $handler($payload, $message);
        } catch (Throwable $e) {
            $this->handleFailure($message, $messageId, $failures, $e);
            return;
        }

        if ($messageId !== null) {
            $this->markProcessed($messageId);
        }
        $message->ack();
    }

    private function retryDue(Closure $handler): void
    {
        $due = array_filter($this->waiting, fn (array $retry): bool => $retry['retryAt'] <= now()->getTimestamp());
        $this->waiting = array_diff_key($this->waiting, $due);

        foreach ($due as $retry) {
            if ($this->stopRequested) {
                return;
            }
            $this->process($retry['message'], $handler, $retry['failures']);
        }
    }

    /**
     * Como mucho 5 s, para atender las señales; como poco 1 s, porque una espera más corta puede
     * vencer con un mensaje a medio leer y dejar la conexión inservible.
     */
    private function waitSeconds(): int
    {
        $retries = array_column($this->waiting, 'retryAt');

        return $retries === [] ? 5 : max(1, min(5, min($retries) - now()->getTimestamp()));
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

    private function handleFailure(AMQPMessage $message, ?string $messageId, int $failures, Throwable $e): void
    {
        try {
            $failures = max($failures, $this->redeliveries($message));
        } catch (Throwable) {
            // Las cabeceras las pone quien publica: si no se entienden, no se reintenta.
            $failures = $this->maxRetries;
        }

        $retryable = !$e instanceof \Error && !$e instanceof \LogicException && !DatabaseError::isCausedByData($e);

        $context = [
            'message_id' => $messageId,
            'retries' => $failures,
            'exception' => $e::class,
            'error' => DatabaseError::messageWithoutValues($e),
        ];

        if (!$retryable || $failures >= $this->maxRetries) {
            LocalLog::write('error', 'Consumer handler failed, sending message to DLQ', $context);
            $message->nack(false);
            return;
        }

        $delay = $this->retryDelays[min($failures, count($this->retryDelays) - 1)] ?? 0;
        LocalLog::write('warning', 'Consumer handler failed, will retry', $context + ['wait_seconds' => $delay]);

        $this->waiting[] = [
            'message' => $message,
            'failures' => $failures + 1,
            'retryAt' => now()->getTimestamp() + $delay,
        ];
    }

    /**
     * Veces que el broker ya había entregado el mensaje (`x-delivery-count`, solo en las colas
     * quorum) o que ha pasado por una DLQ (`x-death`).
     */
    private function redeliveries(AMQPMessage $message): int
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];
        $deliveries = $headers['x-delivery-count'] ?? 0;
        $deaths = $headers['x-death'] ?? [];
        $counts = is_array($deaths) ? array_column(array_filter($deaths, is_array(...)), 'count') : [];

        return max(
            is_numeric($deliveries) ? (int) $deliveries : 0,
            (int) array_sum(array_filter($counts, is_numeric(...))),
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
