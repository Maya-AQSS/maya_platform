<?php

namespace Maya\Messaging\Publishers;

use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Support\AmqpConnectionFactory;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Default MessagePublisher backed by php-amqplib.
 *
 * Every published message carries:
 *   - content_type   = application/json
 *   - delivery_mode  = 2 (persistent)
 *   - message_id     = UUID v4 (idempotency key for consumers)
 *   - timestamp      = unix epoch seconds
 *   - app_id         = config('messaging.app')
 *
 * Channel lifecycle is managed by AmqpConnectionFactory::getPublisherChannel(),
 * which keeps a single channel open for the lifetime of the factory singleton.
 */
class RabbitMQPublisher implements MessagePublisher
{
    public function __construct(
        private readonly AmqpConnectionFactory $factory,
        private readonly string $appId,
        private readonly bool $publisherConfirm = false,
        private readonly bool $mandatory = false,
    ) {}

    public function publish(string $exchange, string $routingKey, array $payload, array $properties = []): void
    {
        if ($exchange === '' || $routingKey === '') {
            throw new \InvalidArgumentException(
                "RabbitMQPublisher: exchange and routingKey must not be empty (exchange='{$exchange}', routingKey='{$routingKey}')"
            );
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        $messageProperties = array_merge([
            'content_type'  => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id'    => Uuid::uuid4()->toString(),
            'timestamp'     => time(),
            'app_id'        => $this->appId,
            'application_headers' => new AMQPTable([
                'x-maya-schema-version' => '1',
            ]),
        ], $properties);

        $message = new AMQPMessage($body, $messageProperties);

        $channel = $this->factory->getPublisherChannel($this->publisherConfirm);

        try {
            $this->send($channel, $message, $exchange, $routingKey);
        } catch (AMQPConnectionClosedException|AMQPChannelClosedException) {
            // En un proceso largo sin publicar, el broker corta por falta de heartbeat y solo se
            // nota al escribir. Se repite con la conexión nueva y el mismo message_id: si el
            // primero llegó, el consumidor descarta el segundo.
            $channel = $this->factory->getPublisherChannel($this->publisherConfirm);
            $this->send($channel, $message, $exchange, $routingKey);
        }
    }

    private function send(AMQPChannel $channel, AMQPMessage $message, string $exchange, string $routingKey): void
    {
        try {
            $channel->basic_publish(
                msg: $message,
                exchange: $exchange,
                routing_key: $routingKey,
                mandatory: $this->mandatory,
            );

            // Only wait synchronously in CLI (queue workers/consumers).
            // In HTTP requests the blocking ack wait would add latency to every response.
            if ($this->publisherConfirm && app()->runningInConsole()) {
                $channel->wait_for_pending_acks(3.0);
            }
        } catch (Throwable $e) {
            // El canal se queda esperando esta confirmación y haría fallar las siguientes.
            $this->factory->discardPublisherChannel();

            throw $e;
        }
    }
}
