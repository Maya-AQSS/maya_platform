<?php

declare(strict_types=1);

namespace Maya\Messaging\Observers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maya\Messaging\Observers\Concerns\NormalizesAuditTemporalPayload;
use Maya\Messaging\Publishers\AuditPublisher;
use Maya\Messaging\Support\AuditRedactor;
use Maya\Messaging\Support\DatabaseError;
use Throwable;

/**
 * Plantilla CRUD → maya.audit para modelos del panel admin.
 *
 * Observers CRUD por entidad publican created/updated/deleted al exchange
 * `maya.audit` vía {@see AuditPublisher}. La publicación se difiere a
 * `DB::afterCommit` para evitar fugar eventos cuando la transacción
 * upstream hace rollback.
 *
 * Cada observer concreto declara:
 *  - `auditEntityType()`: nombre lógico de la entidad (`document`, `comment`, …).
 *  - `auditTemporalKeys()`: campos del payload que deben formatearse como
 *    timestamp ISO-8601 (created_at, updated_at, deleted_at, expires_at, …).
 *  - `resolveAuditUserId()`: actor — habitualmente
 *    {@see self::resolvePanelActorUserId()}.
 *  - `auditSnapshot()` (opcional): payload legible en create/delete; por defecto
 *    atributos Eloquent crudos. Sobrescribir para enriquecer (nombres, slugs, …).
 *
 * Para deletes masivos, los repositorios deben borrar modelos uno a uno
 * para disparar `deleted()` (evitar `query->delete()` directo).
 */
abstract class AbstractAuditableModelObserver
{
    use NormalizesAuditTemporalPayload;

    /** Campos que se ocultan siempre, además de los que declare cada modelo. */
    private const SENSITIVE_KEYS = [
        'password', 'remember_token', 'token', 'access_token', 'refresh_token',
        'secret', 'client_secret', 'api_key', 'private_key',
    ];

    public function __construct(
        protected readonly AuditPublisher $publisher,
    ) {}

    abstract protected function auditEntityType(): string;

    /**
     * Identificador estable del modelo para el evento de audit. Por defecto
     * usa la primary key. Modelos con PK compuesta (M2N de pivote) pueden
     * sobreescribir para componer un id sintético (`a:b`).
     */
    protected function auditEntityId(Model $model): string
    {
        $keyName = $model->getKeyName();

        if (is_array($keyName)) {
            $parts = array_map(
                static fn (string $col): string => (string) ($model->getAttribute($col) ?? ''),
                $keyName,
            );

            return implode(':', $parts);
        }

        return (string) $model->getKey();
    }

    /**
     * @return list<string>
     */
    abstract protected function auditTemporalKeys(): array;

    /**
     * Extra field names whose values must be redacted before publishing. Always
     * redacted, without declaring them here: {@see self::SENSITIVE_KEYS}, the
     * model's `$hidden` and its `encrypted` and `hashed` attributes.
     *
     * @return list<string>
     */
    protected function auditSensitiveKeys(): array
    {
        return [];
    }

    abstract protected function resolveAuditUserId(Model $model): string;

    /**
     * Payload de create/delete. Por defecto columnas del modelo; los observers
     * concretos pueden devolver un snapshot enriquecido.
     *
     * @return array<string, mixed>|null
     */
    protected function auditSnapshot(Model $model): ?array
    {
        return $model->getAttributes();
    }

    protected function auditAfterCreate(string $action, Model $model): void
    {
        $actorUserId = $this->resolveAuditUserId($model);
        // Antes del commit: el modelo puede cambiar otra vez en la misma transacción.
        $snapshot = $this->auditSnapshot($model);

        $this->afterCommit(fn () => $this->publishAudit(
            $action,
            $model,
            null,
            $snapshot,
            $actorUserId,
        ));
    }

    protected function auditAfterUpdate(string $action, Model $model): void
    {
        [$previous, $new] = $this->auditUpdateDiff($model);
        $actorUserId = $this->resolveAuditUserId($model);

        $this->afterCommit(fn () => $this->publishAudit(
            $action,
            $model,
            $previous,
            $new,
            $actorUserId,
        ));
    }

    protected function auditAfterDelete(string $action, Model $model): void
    {
        $actorUserId = $this->resolveAuditUserId($model);
        // Antes del commit: si no se puede leer, el borrado se deshace en vez de quedar sin auditar.
        $snapshot = $this->auditSnapshot($model);

        $this->afterCommit(fn () => $this->publishAudit(
            $action,
            $model,
            $snapshot,
            null,
            $actorUserId,
        ));
    }

    /**
     * Los dos valores, tal como están en la base de datos: `getChanges()` no aplica
     * los casts y `getOriginal()` sí (un `json` saldría como array y un `encrypted`, descifrado).
     *
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>}
     */
    protected function auditUpdateDiff(Model $model): array
    {
        $new = $model->getChanges();
        $previous = array_intersect_key($model->getRawOriginal(), $new);

        return [
            $previous !== [] ? $previous : null,
            $new !== [] ? $new : null,
        ];
    }

    protected function afterCommit(callable $callback): void
    {
        if (DB::transactionLevel() === 0) {
            $callback();

            return;
        }

        DB::afterCommit($callback);
    }

    protected function messagingAppSlug(): string
    {
        return (string) config('messaging.app');
    }

    /**
     * Actor del panel: claim `sub` del JWT (jwt_user) o usuario del guard api.
     */
    protected function resolvePanelActorUserId(?string $fallback = 'system'): string
    {
        $jwtUser = request()->attributes->get('jwt_user');
        if (is_array($jwtUser)) {
            $id = $jwtUser['id'] ?? null;
            if (is_string($id) && $id !== '') {
                return $id;
            }
        }

        $apiUser = auth('api')->user();
        if ($apiUser !== null) {
            $id = $apiUser->getAuthIdentifier();
            if (is_string($id) && $id !== '') {
                return $id;
            }
        }

        $user = request()->user();
        if ($user !== null) {
            $id = $user->getAuthIdentifier();
            if (is_string($id) && $id !== '') {
                return $id;
            }
        }

        return $fallback ?? 'system';
    }

    /**
     * No lanza: el cambio ya está guardado, y una excepción aquí dejaría también sin auditar los
     * demás de la misma transacción.
     *
     * @param  array<string, mixed>|null  $previousValue
     * @param  array<string, mixed>|null  $newValue
     */
    protected function publishAudit(
        string $action,
        Model $model,
        ?array $previousValue,
        ?array $newValue,
        ?string $actorUserId = null,
    ): void {
        if (! config('messaging.audit_enabled', true)) {
            return;
        }

        try {
            $sensitiveKeys = [
                ...self::SENSITIVE_KEYS,
                ...$model->getHidden(),
                ...array_keys(preg_grep('/encrypted|hashed/i', $model->getCasts())),
                ...$this->auditSensitiveKeys(),
            ];

            $this->publisher->publish(
                applicationSlug: $this->messagingAppSlug(),
                entityType: $this->auditEntityType(),
                entityId: $this->auditEntityId($model),
                action: $action,
                userId: $actorUserId ?? $this->resolveAuditUserId($model),
                previousValue: $this->normalizeAuditTemporalPayload(
                    AuditRedactor::redact($previousValue, $sensitiveKeys),
                    $this->auditTemporalKeys()
                ),
                newValue: $this->normalizeAuditTemporalPayload(
                    AuditRedactor::redact($newValue, $sensitiveKeys),
                    $this->auditTemporalKeys()
                ),
            );
        } catch (Throwable $e) {
            Log::critical('audit.event_lost', [
                'model'   => $model::class,
                'key'     => $model->only((array) $model->getKeyName()),
                'action'  => $action,
                'user_id' => $actorUserId,
                'error'   => DatabaseError::messageWithoutValues($e),
            ]);
        }
    }
}
