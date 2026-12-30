<?php

namespace Maya\Messaging\Publishers;

use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Jobs\RetryAmqpPublishJob;
use Maya\Messaging\Support\AmqpConnectionFactory;
use Maya\Messaging\Support\LocalLog;
use Maya\Messaging\Support\MessageBody;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Ramsey\Uuid\Uuid;
use RuntimeException;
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
 *   - user_id        = usuario de la conexión; RabbitMQ rechaza cualquier otro, así que prueba
 *                      quién publica. No se guarda en los reintentos: lo pone cada publicación
 *
 * Confirmaciones (`messaging.publish.confirm`): en consola se esperan y un rechazo (nack) lanza, así
 * que quien publica lo reintenta. En una petición web se comprueban después de enviar la respuesta;
 * lo que quede sin confirmar va a la cola de reintentos, y los logs, al log local.
 *
 * Channel lifecycle is managed by AmqpConnectionFactory::getPublisherChannel(),
 * which keeps a single channel open for the lifetime of the factory singleton.
 */
class RabbitMQPublisher implements MessagePublisher
{
    private const CONFIRM_TIMEOUT = 3.0;

    private const REJECTED = 'RabbitMQ no aceptó el mensaje (nack) o no llega a ninguna cola.';

    /**
     * Mensajes enviados y aún sin confirmar, por spl_object_id(). Se guarda también el mensaje: si
     * se liberase, PHP podría dar su id a otro.
     *
     * `returned`: el broker lo devolvió porque no llega a ninguna cola (opción `mandatory`).
     *
     * @var array<int, array{message: AMQPMessage, exchange: string, routingKey: string, payload: array, properties: array, returned?: true}>
     */
    private array $unconfirmed = [];

    /** Canal con confirmaciones por comprobar al terminar la petición. */
    private ?AMQPChannel $awaitingChannel = null;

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

        $properties += ['message_id' => Uuid::uuid4()->toString()];

        $message = new AMQPMessage(MessageBody::encode($payload), array_merge([
            'content_type'  => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'timestamp'     => time(),
            'app_id'        => $this->appId,
            'user_id'       => $this->factory->user(),
            'application_headers' => new AMQPTable([
                'x-maya-schema-version' => '1',
            ]),
        ], $properties));

        $id = spl_object_id($message);
        $this->unconfirmed[$id] = compact('message', 'exchange', 'routingKey', 'payload', 'properties');

        try {
            $this->send($message, $exchange, $routingKey);
        } catch (Throwable $e) {
            unset($this->unconfirmed[$id]);

            throw $e;
        }
    }

    private function send(AMQPMessage $message, string $exchange, string $routingKey): void
    {
        $channel = $this->factory->getPublisherChannel($this->publisherConfirm);

        try {
            $this->sendThrough($channel, $message, $exchange, $routingKey);
        } catch (AMQPConnectionClosedException|AMQPChannelClosedException) {
            // En un proceso largo sin publicar, el broker corta por falta de heartbeat y solo se
            // nota al escribir. Se repite con la conexión nueva y el mismo message_id: si el
            // primero llegó, el consumidor descarta el segundo.
            $channel = $this->factory->getPublisherChannel($this->publisherConfirm);
            $this->sendThrough($channel, $message, $exchange, $routingKey);
        }
    }

    private function sendThrough(AMQPChannel $channel, AMQPMessage $message, string $exchange, string $routingKey): void
    {
        try {
            if ($this->publisherConfirm) {
                $channel->set_return_listener($this->markReturned(...));
                $channel->set_ack_handler(function (AMQPMessage $acked): void {
                    $id = spl_object_id($acked);

                    // El broker también confirma los mensajes que acaba de devolver.
                    if (!isset($this->unconfirmed[$id]['returned'])) {
                        unset($this->unconfirmed[$id]);
                    }
                });
            }

            $channel->basic_publish(
                msg: $message,
                exchange: $exchange,
                routing_key: $routingKey,
                mandatory: $this->mandatory,
            );

            if (!$this->publisherConfirm) {
                unset($this->unconfirmed[spl_object_id($message)]);
            } elseif (app()->runningInConsole()) {
                $channel->wait_for_pending_acks_returns(self::CONFIRM_TIMEOUT);

                if (isset($this->unconfirmed[spl_object_id($message)])) {
                    throw new RuntimeException(self::REJECTED);
                }
            } else {
                $this->confirmAfterResponse($channel);
            }
        } catch (Throwable $e) {
            // El canal se queda esperando esta confirmación y haría fallar las siguientes.
            $this->factory->discardPublisherChannel();

            throw $e;
        }
    }

    private function markReturned(int $code, string $text, string $exchange, string $routingKey, AMQPMessage $returned): void
    {
        foreach ($this->unconfirmed as $id => $pending) {
            if ($pending['message']->get('message_id') === $returned->get('message_id')) {
                $this->unconfirmed[$id]['returned'] = true;
            }
        }
    }

    private function confirmAfterResponse(AMQPChannel $channel): void
    {
        $scheduled = $this->awaitingChannel !== null;
        $this->awaitingChannel = $channel;

        if ($scheduled) {
            return;
        }

        app()->terminating(function (): void {
            $error = self::REJECTED;

            try {
                $this->awaitingChannel?->wait_for_pending_acks_returns(self::CONFIRM_TIMEOUT);
            } catch (Throwable $e) {
                $error = $e->getMessage();
                $this->factory->discardPublisherChannel();
            }

            $unconfirmed = $this->unconfirmed;
            $this->unconfirmed = [];
            $this->awaitingChannel = null;

            foreach ($unconfirmed as $lost) {
                $this->recover($lost, $error);
            }
        });
    }

    /**
     * @param  array{message: AMQPMessage, exchange: string, routingKey: string, payload: array, properties: array}  $lost
     */
    private function recover(array $lost, string $error): void
    {
        $isLog = $lost['exchange'] === config('messaging.exchanges.logs');

        LocalLog::write($isLog ? LocalLog::levelFor($lost['payload']['severity'] ?? '') : 'warning', 'amqp.publish_unconfirmed', [
            'exchange'    => $lost['exchange'],
            'routing_key' => $lost['routingKey'],
            'message_id'  => $lost['properties']['message_id'],
            'error'       => $error,
        ] + ($isLog ? ['log' => $lost['payload']] : []));

        if (!$isLog) {
            RetryAmqpPublishJob::enqueue($lost['exchange'], $lost['routingKey'], $lost['payload'], $lost['properties']);
        }
    }
}
