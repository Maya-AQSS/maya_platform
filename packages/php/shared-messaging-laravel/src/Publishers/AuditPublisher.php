<?php

namespace Maya\Messaging\Publishers;

use Illuminate\Support\Facades\Log;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Jobs\RetryAmqpPublishJob;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Publishes audit events to the maya.audit exchange.
 *
 * Routing key: <application_slug>.<entity_type>.<action>
 * Queue:       audit.ingest  (#) → persisted in maya_audit.audit_log
 *
 * Failure policy — un fallo en auditoría nunca bloquea la operación del usuario
 * ni lanza una excepción al controlador:
 *   1. Si no se puede publicar, se avisa (`audit.publish_failed`) y se encola
 *      {@see RetryAmqpPublishJob} con el mismo `message_id`.
 *   2. Si la cola también falla, `amqp.queue_fallback_failed` (critical) deja
 *      constancia de qué evento se perdió y de los campos que cambiaron, sin
 *      sus valores.
 */
class AuditPublisher
{
    private bool $warnedAboutTimezone = false;

    public function __construct(
        private readonly MessagePublisher $publisher,
        private readonly string $exchange,
    ) {}

    public function publish(
        string $applicationSlug,
        string $entityType,
        string $entityId,
        string $action,
        string $userId,
        ?string $blockId = null,
        ?array $previousValue = null,
        ?array $newValue = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): void {
        $payload = array_filter([
            'application_slug' => $applicationSlug,
            'entity_type'      => $entityType,
            'entity_id'        => $entityId,
            'block_id'         => $blockId,
            'action'           => $action,
            'user_id'          => $userId,
            'ip_address'       => $ipAddress,
            'user_agent'       => $userAgent,
            'previous_value'   => $previousValue,
            'new_value'        => $newValue,
            'occurred_at'      => $this->occurredAtForPayload(),
        ], fn ($v) => $v !== null);

        $routingKey = "{$applicationSlug}.{$entityType}.{$action}";
        $properties = ['message_id' => Uuid::uuid4()->toString()];

        try {
            $this->publisher->publish(
                exchange: $this->exchange,
                routingKey: $routingKey,
                payload: $payload,
                properties: $properties,
            );
        } catch (Throwable $e) {
            Log::warning('audit.publish_failed', [
                'exchange'         => $this->exchange,
                'application_slug' => $applicationSlug,
                'entity_type'      => $entityType,
                'entity_id'        => $entityId,
                'action'           => $action,
                'user_id'          => $userId,
                'error'            => $e->getMessage(),
            ]);

            RetryAmqpPublishJob::enqueue($this->exchange, $routingKey, $payload, $properties, [
                'application_slug' => $applicationSlug,
                'entity_type'      => $entityType,
                'entity_id'        => $entityId,
                'block_id'         => $blockId,
                'action'           => $action,
                'user_id'          => $userId,
                'occurred_at'      => $payload['occurred_at'],
                'changed_fields'   => array_keys(($previousValue ?? []) + ($newValue ?? [])),
            ]);
        }
    }

    /**
     * Marca temporal del evento. Si existe {@see config('messaging.audit_timestamp_timezone')}
     * (IANA, p. ej. Europe/Madrid), se emite ISO 8601 con offset local para alinear con UIs que
     * muestran payloads sin convertir UTC; si no, o si la zona no es válida, UTC con sufijo Z.
     */
    private function occurredAtForPayload(): string
    {
        $tz = config('messaging.audit_timestamp_timezone');
        if (is_string($tz) && $tz !== '') {
            try {
                return now()->timezone($tz)->toIso8601String();
            } catch (Throwable $e) {
                if (! $this->warnedAboutTimezone) {
                    $this->warnedAboutTimezone = true;
                    Log::warning('audit.invalid_timezone', ['timezone' => $tz, 'error' => $e->getMessage()]);
                }
            }
        }

        return now()->utc()->toIso8601ZuluString();
    }
}
