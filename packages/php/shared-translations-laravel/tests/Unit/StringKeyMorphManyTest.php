<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Maya\Translations\Models\Translation;
use Maya\Translations\Relations\StringKeyMorphMany;
use Tests\Fixtures\IntKeyTranslatable;

/**
 * Regresión del fix morph FK varchar vs clave entera en Postgres.
 *
 * El bug (operator does not exist: character varying = integer) es Postgres-
 * específico; estos tests corren sobre sqlite (Testbench), así que en vez de
 * provocar el error SQL verificamos la FORMA del SQL generado: el id del padre
 * debe ir BINDEADO (`in (?)`) en lugar de incrustado crudo por whereIntegerInRaw
 * (`in (1)`). Esa diferencia es independiente del motor de BD.
 */
it('uses StringKeyMorphMany for the translations relation', function () {
    $model = IntKeyTranslatable::create(['name' => 'x']);

    expect($model->translations())->toBeInstanceOf(StringKeyMorphMany::class);
});

it('binds the morph id as a string on eager load (no whereIntegerInRaw)', function () {
    $model = IntKeyTranslatable::create(['name' => 'x']);

    $relation = Relation::noConstraints(fn () => $model->translations());
    $relation->addEagerConstraints([$model]);

    $sql = $relation->getQuery()->toSql();

    expect($sql)->toContain('in (?)')
        ->and($sql)->not->toContain('in ('.$model->getKey().')');
});

it('returns the parent key as a string for lazy/updateOrCreate constraints', function () {
    $model = IntKeyTranslatable::create(['name' => 'x']);

    expect($model->translations()->getParentKey())
        ->toBeString()
        ->toBe((string) $model->getKey());
});

it('no guarda ni lee traducciones de un modelo sin guardar', function () {
    expect(fn () => (new IntKeyTranslatable)->syncTranslations('name', ['es' => 'huérfana']))
        ->toThrow(QueryException::class);

    expect(Translation::count())->toBe(0)
        ->and((new IntKeyTranslatable)->translations()->getParentKey())->toBeNull()
        ->and((new IntKeyTranslatable)->translate('name', 'es'))->toBeNull();
});

it('filtra y cuenta por traducciones', function () {
    $with = IntKeyTranslatable::create(['name' => 'x']);
    IntKeyTranslatable::create(['name' => 'y']);
    $with->syncTranslations('name', ['es' => 'uno', 'va' => 'un']);

    expect(IntKeyTranslatable::whereHas('translations')->pluck('id')->all())->toBe([$with->id])
        ->and(IntKeyTranslatable::withCount('translations')->orderBy('id')->pluck('translations_count')->all())->toBe([2, 0]);
});

it('en Postgres compara la clave entera como texto en whereHas y withCount', function (Closure $query) {
    // Basta con generar el SQL: no llega a conectarse.
    config(['database.connections.pg' => ['driver' => 'pgsql', 'host' => 'sin.conexion', 'database' => 'x', 'prefix' => '']]);

    expect($query(IntKeyTranslatable::on('pg'))->toSql())->toContain(
        'where cast("int_key_translatables"."id" as text) = "translations"."translatable_id"',
    )->toContain('"translations"."translatable_type" = ?');
})->with([
    'whereHas' => [fn (Builder $query) => $query->whereHas('translations')],
    'withCount' => [fn (Builder $query) => $query->withCount('translations')],
]);

it('devuelve lo recién guardado aunque la relación ya estuviera cargada', function () {
    $model = IntKeyTranslatable::create(['name' => 'x']);
    $model->syncTranslations('name', ['es' => 'viejo']);
    expect($model->translate('name', 'es'))->toBe('viejo');

    $model->syncTranslations('name', ['es' => 'nuevo', 'va' => 'nou']);

    expect($model->translationsMap())->toBe(['name' => ['es' => 'nuevo', 'va' => 'nou']]);
});

it('no deja un campo a medias si falla un idioma', function () {
    $model = IntKeyTranslatable::create(['name' => 'x']);
    $model->syncTranslations('name', ['es' => 'viejo', 'va' => 'vell']);
    Translation::saving(fn (Translation $row) => $row->locale === 'va' ? throw new RuntimeException('fallo') : null);

    try {
        expect(fn () => $model->syncTranslations('name', ['es' => 'nuevo', 'va' => 'nou']))->toThrow(RuntimeException::class);
    } finally {
        Translation::flushEventListeners();
    }

    expect($model->fresh()->translationsMap())->toBe(['name' => ['es' => 'viejo', 'va' => 'vell']]);
});

it('round-trips translations through sync, eager and lazy reads', function () {
    $model = IntKeyTranslatable::create(['name' => 'x']);

    $model->syncTranslations('name', ['es' => 'Hola', 'va' => 'Hola (va)']);

    expect($model->fresh(['translations'])->translations)->toHaveCount(2);
    expect($model->fresh()->translate('name', 'va', 'es'))->toBe('Hola (va)');
    expect($model->fresh()->translate('name', 'en', 'es'))->toBe('Hola'); // fallback

    // Segunda pasada: updateOrCreate sobre filas existentes + borrado de stale.
    $model->syncTranslations('name', ['es' => 'Hola v2']);
    expect($model->fresh(['translations'])->translations)->toHaveCount(1);
    expect($model->fresh()->translate('name', 'es', 'es'))->toBe('Hola v2');
});
