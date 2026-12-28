<?php

namespace Maya\Messaging\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Maya\Messaging\Contracts\MessagePublisher;
use Throwable;

/**
 * Reintenta un publish AMQP fallido usando una cola de Laravel como buffer
 * cuando RabbitMQ no está disponible.
 *
 * Usado por AuditPublisher, NotificationPublisher y AlertPublisher.
 * LogPublisher queda excluido: los logs que no se publican van al log local,
 * el volumen es alto y reintentar logs retrasados tiene poco valor operativo.
 *
 * Conexión de cola (por orden): `messaging.retry.connection`; si no está
 * definida y la cola por defecto es `rabbitmq` (desarrollo), `database`, porque
 * reintentar RabbitMQ a través de RabbitMQ no tiene sentido; en cualquier otro
 * caso la cola por defecto de la app (en producción, Redis), que sí tiene un
 * `queue:work` que la procesa.
 *
 * Cinco intentos, con esperas de 30, 60, 120 y 300 s entre ellos: 8,5 minutos.
 * Después queda en `failed_jobs` (`queue:retry` lo vuelve a encolar).
 */
class RetryAmqpPublishJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [30, 60, 120, 300];

    private readonly array $payload;

    public function __construct(
        private readonly string $exchange,
        private readonly string $routingKey,
        array $payload,
        private readonly array $properties = [],
    ) {
        // La cola guarda el job como JSON y rechaza el texto que no sea UTF-8 (un User-Agent, p. ej.):
        // se sustituye igual que al publicar. Decodificar como objetos conserva `{}` frente a `[]`.
        $this->payload = (array) json_decode(
            json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            flags: JSON_THROW_ON_ERROR,
        );

        $connection = self::resolveConnection();

        if ($connection !== null) {
            $this->connection = $connection;
        }
    }

    /**
     * Encola el reintento de un mensaje que no se pudo publicar. Si la cola también falla, el
     * mensaje se pierde: queda en el log cuál era, con lo que añada `$context`.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $properties  con el `message_id` del primer intento, para que el
     *                                            consumidor descarte el duplicado si aquel llegó
     * @param  array<string, mixed>  $context     sin valores del payload: pueden ser sensibles
     */
    public static function enqueue(
        string $exchange,
        string $routingKey,
        array $payload,
        array $properties,
        array $context = [],
    ): void {
        try {
            self::dispatch($exchange, $routingKey, $payload, $properties);
        } catch (Throwable $e) {
            Log::critical('amqp.queue_fallback_failed', [
                'exchange'    => $exchange,
                'routing_key' => $routingKey,
                'message_id'  => $properties['message_id'] ?? null,
                ...$context,
                // El mensaje de QueryException lleva el SQL con el job entero.
                'error'       => ($e instanceof QueryException ? $e->getPrevious() ?? $e : $e)->getMessage(),
            ]);
        }
    }

    /**
     * @return string|null null → conexión de cola por defecto de la app
     */
    public static function resolveConnection(): ?string
    {
        $configured = config('messaging.retry.connection');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return config('queue.default') === 'rabbitmq' ? 'database' : null;
    }

    public function handle(MessagePublisher $publisher): void
    {
        $publisher->publish(
            exchange: $this->exchange,
            routingKey: $this->routingKey,
            payload: $this->payload,
            properties: $this->properties,
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('amqp.retry_exhausted', [
            'exchange'    => $this->exchange,
            'routing_key' => $this->routingKey,
            'tries'       => $this->tries,
            'error'       => $exception->getMessage(),
        ]);
    }
}
