<?php

namespace Maya\Messaging\Support;

use Illuminate\Support\Facades\Cache;
use Maya\Messaging\Exceptions\BrokerUnavailableException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory as AmqpLibConnectionFactory;
use Throwable;

/**
 * Lazy-connected, reusable connections to RabbitMQ.
 *
 * The actual TCP connection is deferred until the first use — important for CLI
 * commands and short-lived HTTP handlers that may never publish.
 *
 * Publishing uses its own connection, so that discarding it after a failure does
 * not stop a consumer running in the same process.
 *
 * Cuando no se puede abrir la conexión para publicar, se deja una marca en la caché de la app y
 * durante `cooldown` segundos ningún proceso vuelve a intentarlo: con el broker caído, solo la
 * primera petición espera `connection_timeout`. Si la caché también falla, se intenta siempre.
 */
class AmqpConnectionFactory
{
    private ?AbstractConnection $connection = null;
    private ?AbstractConnection $publisherConnection = null;
    private ?AMQPChannel $publisherChannel = null;
    private bool $publisherConfirmSelected = false;

    public function __construct(
        private readonly array $config,
    ) {
        $heartbeat = $this->config['heartbeat'] ?? 60;
        if ($heartbeat < 30) {
            throw new \InvalidArgumentException(
                "AMQP heartbeat must be >= 30 seconds to avoid silent connection drops; got {$heartbeat}s. Set RABBITMQ_HEARTBEAT >= 30."
            );
        }
    }

    /** Usuario con el que se abren todas las conexiones. */
    public function user(): ?string
    {
        return ($this->config['user'] ?? '') === '' ? null : (string) $this->config['user'];
    }

    /** Connection for consumers. */
    public function connection(): AbstractConnection
    {
        if ($this->connection === null || !$this->connection->isConnected()) {
            $this->connection = $this->newConnection();
        }

        return $this->connection;
    }

    /**
     * Returns the shared publishing channel, opening it lazily and calling
     * confirm_select once if $confirm is true. Reopens automatically if closed.
     *
     * @throws BrokerUnavailableException if the broker failed a few seconds ago
     */
    public function getPublisherChannel(bool $confirm = false): AMQPChannel
    {
        $open = $this->publisherChannel !== null && $this->publisherChannel->is_open();

        if (!$open && $this->isCoolingDown()) {
            throw new BrokerUnavailableException('RabbitMQ no respondió hace unos segundos; no se reintenta todavía.');
        }

        try {
            if (!$open) {
                $this->discardPublisherChannel();
                $this->publisherConnection = $this->newConnection();
                $this->publisherChannel = $this->publisherConnection->channel();
            }

            if ($confirm && !$this->publisherConfirmSelected) {
                $this->publisherChannel->confirm_select();
                $this->publisherConfirmSelected = true;
            }
        } catch (Throwable $e) {
            $this->discardPublisherChannel();
            $this->startCooldown();

            throw $e;
        }

        return $this->publisherChannel;
    }

    /**
     * Drops the publishing connection after a failure; the next publish opens a new one.
     */
    public function discardPublisherChannel(): void
    {
        if ($this->publisherConnection !== null) {
            // Se corta el socket sin la despedida de AMQP, que espera respuesta del broker.
            $this->publisherConnection->set_close_on_destruct(false);
            $this->publisherConnection->getIO()->close();
        }

        $this->publisherConnection = null;
        $this->publisherChannel = null;
        $this->publisherConfirmSelected = false;
    }

    public function close(): void
    {
        foreach ([$this->publisherConnection, $this->connection] as $connection) {
            if ($connection !== null && $connection->isConnected()) {
                $connection->close();
            }
        }

        $this->publisherConnection = null;
        $this->publisherChannel = null;
        $this->publisherConfirmSelected = false;
        $this->connection = null;
    }

    private function newConnection(): AbstractConnection
    {
        $timeout = (float) ($this->config['read_write_timeout'] ?? 3.0);

        $config = new AMQPConnectionConfig();
        $config->setIsLazy(true);
        $config->setHost($this->config['host']);
        $config->setPort($this->config['port']);
        $config->setUser((string) $this->user());
        $config->setPassword((string) $this->config['password']);
        $config->setVhost($this->config['vhost'] ?? '/');
        $config->setHeartbeat($this->config['heartbeat'] ?? 60);
        $config->setConnectionTimeout((float) ($this->config['connection_timeout'] ?? 1.0));
        $config->setReadTimeout($timeout);
        $config->setWriteTimeout($timeout);
        // Sin él, abrir un canal en un broker colgado espera sin límite.
        $config->setChannelRPCTimeout($timeout);

        return AmqpLibConnectionFactory::create($config);
    }

    private function isCoolingDown(): bool
    {
        try {
            return Cache::has($this->cooldownKey());
        } catch (Throwable) {
            return false;
        }
    }

    private function startCooldown(): void
    {
        $seconds = (int) ($this->config['cooldown'] ?? 10);

        if ($seconds <= 0) {
            return;
        }

        try {
            Cache::put($this->cooldownKey(), 1, $seconds);
        } catch (Throwable) {
            // Sin caché no hay pausa: la siguiente publicación lo vuelve a intentar.
        }
    }

    private function cooldownKey(): string
    {
        return 'messaging:broker_down:' . md5(implode('|', [
            $this->config['host'],
            $this->config['port'],
            $this->config['vhost'] ?? '/',
        ]));
    }
}
