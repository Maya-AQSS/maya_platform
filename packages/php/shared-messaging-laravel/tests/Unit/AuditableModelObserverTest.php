<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Observers\AbstractAuditableModelObserver;
use Maya\Messaging\Publishers\AuditPublisher;
use Monolog\Handler\TestHandler;

class ExpedienteDePrueba extends Model
{
    protected $table = 'expedientes';

    protected $guarded = [];

    protected $hidden = ['pin'];

    protected function casts(): array
    {
        return [
            'contenido' => 'array',
            'dni' => 'encrypted',
            'clave' => 'hashed',
            'caduca_el' => 'datetime',
        ];
    }
}

class ExpedienteDePruebaObserver extends AbstractAuditableModelObserver
{
    protected function auditEntityType(): string
    {
        return 'expediente';
    }

    protected function auditTemporalKeys(): array
    {
        return ['created_at', 'updated_at', 'caduca_el'];
    }

    protected function auditSensitiveKeys(): array
    {
        return ['iban'];
    }

    protected function resolveAuditUserId(Model $model): string
    {
        return 'u1';
    }

    protected function auditSnapshot(Model $model): ?array
    {
        return $model->estado === 'ilegible' && ! $model->exists
            ? throw new RuntimeException('Odoo caído')
            : parent::auditSnapshot($model);
    }

    protected function auditEntityId(Model $model): string
    {
        return $model->estado === 'sin entidad'
            ? throw new RuntimeException('Odoo caído')
            : parent::auditEntityId($model);
    }

    public function created(Model $model): void
    {
        $this->auditAfterCreate('created', $model);
    }

    public function updated(Model $model): void
    {
        $this->auditAfterUpdate('updated', $model);
    }

    public function deleted(Model $model): void
    {
        $this->auditAfterDelete('deleted', $model);
    }
}

beforeEach(function (): void {
    config([
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'database.default' => 'sqlite',
        'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    Schema::create('expedientes', function ($table): void {
        $table->id();
        foreach (['estado', 'contenido', 'dni', 'clave', 'pin', 'iban', 'caduca_el'] as $columna) {
            $table->text($columna)->nullable();
        }
        $table->timestamps();
    });

    $this->eventos = [];
    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->andReturnUsing(function (...$args): void {
        $this->eventos[] = $args[2];
    });
    $this->app->instance(MessagePublisher::class, $broker);

    ExpedienteDePrueba::observe(ExpedienteDePruebaObserver::class);
});

afterEach(fn () => ExpedienteDePrueba::flushEventListeners());

it('publica quién, qué y sobre qué entidad', function (): void {
    ExpedienteDePrueba::create(['estado' => 'borrador'])->delete();

    expect(array_column($this->eventos, 'action'))->toBe(['created', 'deleted'])
        ->and($this->eventos[0])->toMatchArray(['application_slug' => 'test-app', 'entity_type' => 'expediente', 'entity_id' => '1', 'user_id' => 'u1'])
        ->and($this->eventos[0]['new_value']['estado'])->toBe('borrador')
        ->and($this->eventos[0])->not->toHaveKey('previous_value')
        ->and($this->eventos[1]['previous_value']['estado'])->toBe('borrador')
        ->and($this->eventos[1])->not->toHaveKey('new_value');
});

it('no publica con la auditoría desactivada', function (): void {
    config(['messaging.audit_enabled' => false]);

    ExpedienteDePrueba::create(['estado' => 'borrador']);

    expect($this->eventos)->toBe([]);
});

it('da el valor anterior y el nuevo en el mismo formato', function (): void {
    $expediente = ExpedienteDePrueba::create(['contenido' => ['tipo' => 'a'], 'caduca_el' => '2026-01-01 10:00:00']);

    $expediente->update(['contenido' => ['tipo' => 'b'], 'caduca_el' => '2026-02-01 10:00:00']);

    expect($this->eventos[1]['previous_value'])->toMatchArray(['contenido' => '{"tipo":"a"}', 'caduca_el' => '2026-01-01T10:00:00Z'])
        ->and($this->eventos[1]['new_value'])->toMatchArray(['contenido' => '{"tipo":"b"}', 'caduca_el' => '2026-02-01T10:00:00Z']);
});

it('no publica secretos', function (): void {
    $expediente = ExpedienteDePrueba::create([
        'dni' => 'SECRETO-1', 'clave' => 'SECRETO-2', 'pin' => 'SECRETO-3', 'iban' => 'SECRETO-4',
        'contenido' => ['smtp' => ['password' => 'SECRETO-5'], 'título' => 'Acta'],
    ]);
    $expediente = ExpedienteDePrueba::find($expediente->id);
    $expediente->update(['dni' => 'SECRETO-6', 'clave' => 'SECRETO-7', 'pin' => 'SECRETO-8', 'contenido' => ['token' => 'SECRETO-9']]);
    $expediente->delete();

    $todo = json_encode($this->eventos);
    [$creado, $cambiado] = $this->eventos;

    expect($todo)->not->toContain('SECRETO')
        ->and($todo)->not->toContain($expediente->getRawOriginal('clave'))
        ->and($creado['new_value'])->toMatchArray([
            'dni' => '[REDACTED]', 'clave' => '[REDACTED]', 'pin' => '[REDACTED]', 'iban' => '[REDACTED]',
            'contenido' => '{"smtp":{"password":"[REDACTED]"},"título":"Acta"}',
        ])
        ->and(array_keys($cambiado['previous_value']))->toContain('dni', 'clave', 'pin', 'contenido')
        ->and($cambiado['previous_value']['dni'])->toBe('[REDACTED]');
});

it('el evento de creación lleva el estado inicial aunque cambie en la misma transacción', function (): void {
    DB::transaction(function (): void {
        ExpedienteDePrueba::create(['estado' => 'borrador'])->update(['estado' => 'publicado']);
        expect($this->eventos)->toBe([]);
    });

    expect($this->eventos[0]['new_value']['estado'])->toBe('borrador')
        ->and($this->eventos[1]['previous_value']['estado'])->toBe('borrador')
        ->and($this->eventos[1]['new_value']['estado'])->toBe('publicado');
});

it('no borra lo que no se puede auditar', function (): void {
    $expediente = ExpedienteDePrueba::create(['estado' => 'ilegible']);

    expect(fn () => DB::transaction(fn () => $expediente->delete()))->toThrow(RuntimeException::class, 'Odoo caído')
        ->and(ExpedienteDePrueba::count())->toBe(1);
});

it('un registro que no se puede auditar queda en el log y no arrastra a los demás', function (): void {
    config(['logging.default' => 'memoria', 'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

    DB::transaction(function (): void {
        ExpedienteDePrueba::create(['estado' => 'sin entidad']);
        ExpedienteDePrueba::create(['estado' => 'borrador']);
    });

    expect(array_column($this->eventos, 'entity_id'))->toBe(['2']);
    $avisos = Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords();
    expect($avisos)->toHaveCount(1)
        ->and($avisos[0]->level->getName())->toBe('CRITICAL')
        ->and($avisos[0]->context)->toBe([
            'model' => ExpedienteDePrueba::class, 'key' => ['id' => 1], 'action' => 'created', 'user_id' => 'u1', 'error' => 'Odoo caído',
        ]);
});

it('no publica lo que se deshace', function (): void {
    try {
        DB::transaction(function (): void {
            ExpedienteDePrueba::create(['estado' => 'borrador']);
            throw new RuntimeException('se deshace');
        });
    } catch (RuntimeException) {
    }

    expect($this->eventos)->toBe([]);
});
