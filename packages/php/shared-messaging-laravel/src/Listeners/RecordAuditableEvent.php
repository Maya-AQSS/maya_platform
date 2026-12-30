<?php

namespace Maya\Messaging\Listeners;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Maya\Messaging\Contracts\AuditableEvent;
use Maya\Messaging\Publishers\AuditPublisher;
use Maya\Messaging\Support\DatabaseError;
use Throwable;

/**
 * Wildcard-invoked listener. Recibe cualquier Event que implemente
 * {@see AuditableEvent} y delega al AuditPublisher la publicación al
 * exchange `maya.audit`. El guard `DB::afterCommit()` vive en el
 * dispatch wildcard del {@see \Maya\Messaging\Providers\MessagingServiceProvider}.
 *
 * No lanza: el cambio ya está guardado, y una excepción aquí dejaría también sin auditar los
 * demás eventos de la misma transacción.
 */
class RecordAuditableEvent
{
    public function __construct(
        private readonly AuditPublisher $publisher,
    ) {}

    public function handle(AuditableEvent $event): void
    {
        try {
            $this->publisher->publish(...$event->toAuditPayload());
        } catch (Throwable $e) {
            Log::critical('audit.event_lost', [
                'event' => $event::class,
                'ids'   => $this->identifiers($event),
                'error' => DatabaseError::messageWithoutValues($e),
            ]);
        }
    }

    /**
     * Los modelos del evento y sus propiedades `…Id`: qué cambio falta y quién lo hizo.
     *
     * @return array<string, mixed>
     */
    private function identifiers(AuditableEvent $event): array
    {
        $ids = [];

        foreach (get_object_vars($event) as $name => $value) {
            if ($value instanceof Model) {
                $ids[$name] = $value->getKey();
            } elseif (is_scalar($value) && str_ends_with(strtolower($name), 'id')) {
                $ids[$name] = $value;
            }
        }

        return $ids;
    }
}
