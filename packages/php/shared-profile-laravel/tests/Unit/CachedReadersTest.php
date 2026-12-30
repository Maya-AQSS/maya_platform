<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Maya\Profile\Repositories\Readers\AcademicDataReader;
use Maya\Profile\Repositories\Resolvers\FdwAcademicResolver;
use Maya\Profile\Repositories\Resolvers\FdwEnrichedJwtResolver;
use Tests\Support\UsesPostgres;

uses(UsesPostgres::class);

/** Crea la tabla que hace de vista FDW y la rellena. */
function seedView(string $table, array $rows): void
{
    Schema::create($table, function ($blueprint) use ($rows): void {
        foreach (array_keys($rows[0]) as $column) {
            $blueprint->string($column)->nullable();
        }
    });
    DB::table($table)->insert($rows);
}

function seedAcademicViews(): void
{
    seedView('user_study_types', [['user_id' => 'u1', 'study_type_id' => '7']]);
    seedView('user_studies', [['user_id' => 'u1', 'study_id' => '11']]);
    seedView('user_course_modules', [['user_id' => 'u1', 'module_id' => '101']]);
    seedView('team_members', [
        ['user_id' => 'u1', 'team_id' => '1', 'role' => 'member'],
        ['user_id' => 'u1', 'team_id' => '2', 'role' => 'member'],
    ]);
    seedView('teams', [
        ['id' => '1', 'code' => 'INF', 'name' => 'Informática', 'description' => null, 'is_department' => '1', 'deleted_at' => null],
        ['id' => '2', 'code' => 'TIC', 'name' => 'Equipo TIC', 'description' => null, 'is_department' => '0', 'deleted_at' => null],
    ]);
    seedView('study_types', [['id' => '7', 'code' => 'FP', 'name' => 'Formación Profesional']]);
    seedView('studies', [['id' => '11', 'code' => 'DAW', 'name' => 'Desarrollo web', 'study_type_id' => '7']]);
    seedView('course_modules', [['id' => '101', 'code' => 'BD', 'name' => 'Bases de datos', 'study_id' => '11']]);
}

it('AcademicDataReader::read devuelve lo mismo al leerlo de la caché', function (): void {
    seedAcademicViews();
    $expected = [
        'study_type_ids' => ['7'],
        'study_ids' => ['11'],
        'module_ids' => ['101'],
        'department_ids' => ['1'],
        'team_ids' => ['2'],
    ];

    $first = (new AcademicDataReader)->read('u1');
    DB::table('user_studies')->delete();

    expect($first)->toBe($expected)
        ->and((new AcademicDataReader)->read('u1'))->toBe($expected);
});

it('AcademicDataReader::readDetailed devuelve lo mismo al leerlo de la caché', function (): void {
    seedAcademicViews();

    $first = (new AcademicDataReader)->readDetailed('u1');
    DB::table('team_members')->delete();

    expect($first)->toBe([
        'study_types' => [['id' => '7', 'code' => 'FP', 'name' => 'Formación Profesional']],
        'studies' => [['id' => '11', 'code' => 'DAW', 'name' => 'Desarrollo web', 'study_type_id' => '7']],
        'modules' => [['id' => '101', 'code' => 'BD', 'name' => 'Bases de datos', 'study_id' => '11']],
        'teams' => [
            ['id' => '1', 'code' => 'INF', 'name' => 'Informática', 'is_department' => true],
            ['id' => '2', 'code' => 'TIC', 'name' => 'Equipo TIC', 'is_department' => false],
        ],
        '_status' => ['study_types' => 'ok', 'studies' => 'ok', 'modules' => 'ok', 'teams' => 'ok'],
    ])->and((new AcademicDataReader)->readDetailed('u1'))->toBe($first);
});

it('FdwEnrichedJwtResolver devuelve los mismos permisos al leerlos de la caché', function (): void {
    seedView('user_resolved_permissions', [
        ['user_id' => 'u1', 'permission_slug' => 'alerts.manage'],
        ['user_id' => 'u1', 'permission_slug' => 'dms.view'],
    ]);
    $permissions = fn (): array => (new FdwEnrichedJwtResolver)->resolve('u1', ['id' => 'u1'])->extra['permissions'];

    $first = $permissions();
    DB::table('user_resolved_permissions')->delete();

    expect($first)->toBe(['alerts.manage', 'dms.view'])
        ->and($permissions())->toBe($first);
});

// ─── Vistas que no se pueden leer ─────────────────────────────────────────────

it('un fallo de las vistas no se recuerda como «sin asignaciones»', function (string $method, string $block): void {
    Log::spy();
    (new AcademicDataReader)->{$method}('u1');
    Log::shouldHaveReceived('warning')->times(4)->with('Academic data unavailable', Mockery::on(
        fn (array $context): bool => ! str_contains($context['error'], 'u1'),
    ));

    seedAcademicViews();
    $this->travel(31)->seconds();
    expect((new AcademicDataReader)->{$method}('u1')[$block])->not->toBe([]);

    DB::table('user_studies')->delete();
    $this->travel(31)->seconds();
    expect((new AcademicDataReader)->{$method}('u1')[$block])->not->toBe([]);
})->with([
    'read' => ['read', 'study_ids'],
    'readDetailed' => ['readDetailed', 'studies'],
]);

it('loadTeamsWithDetails registra que no ha podido leer los equipos', function (): void {
    Log::spy();

    expect((new AcademicDataReader)->loadTeamsWithDetails('u1'))->toBe([]);

    Log::shouldHaveReceived('warning')->once()->with('Academic data unavailable', Mockery::on(
        fn (array $context): bool => $context['block'] === 'teams',
    ));
});

it('distingue «sin permisos» de «no se han podido leer»', function (): void {
    Log::spy();
    $extra = fn (): array => (new FdwAcademicResolver)->resolve('u1', ['id' => 'u1'])->extra;

    expect($extra())->toMatchArray(['permissions' => [], '_status' => ['permissions' => 'unavailable']]);
    Log::shouldHaveReceived('warning')->with('User permissions unavailable', Mockery::type('array'))->once();

    seedView('user_resolved_permissions', [['user_id' => 'otro', 'permission_slug' => 'dms.view']]);
    expect($extra())->toMatchArray(['permissions' => []])->not->toHaveKey('_status');
});

it('un error que no es de la base de datos no se disfraza de datos vacíos', function (Closure $read): void {
    DB::shouldReceive('table')->andThrow(new LogicException('fallo de programación'));

    expect($read)->toThrow(LogicException::class);
})->with([
    'read' => [fn () => (new AcademicDataReader)->read('u1')],
    'equipos' => [fn () => (new AcademicDataReader)->loadTeamsWithDetails('u1')],
    'permisos' => [fn () => (new FdwEnrichedJwtResolver)->resolve('u1', ['id' => 'u1'])],
]);

it('invalidate() borra las dos entradas', function (): void {
    seedAcademicViews();
    $reader = new AcademicDataReader;
    $reader->read('u1');
    $reader->readDetailed('u1');

    $reader->invalidate('u1');

    expect(Cache::has('me_academic:u1'))->toBeFalse()->and(Cache::has('me_academic_detailed:u1'))->toBeFalse();
});

it('cruza las vistas en PostgreSQL aunque tipen distinto el identificador', function (): void {
    $this->setUpPostgres();
    DB::unprepared("
        CREATE TABLE study_types AS SELECT 7 AS id, 'FP' AS code, 'Formación Profesional' AS name;
        CREATE TABLE user_study_types AS SELECT 'u1' AS user_id, '7' AS study_type_id;
        CREATE TABLE studies AS SELECT 11 AS id, 'DAW' AS code, 'Desarrollo web' AS name, 7 AS study_type_id;
        CREATE TABLE user_studies AS SELECT 'u1' AS user_id, '11' AS study_id;
        CREATE TABLE course_modules AS SELECT '11_101' AS id, 'BD' AS code, 'Bases de datos' AS name, 11 AS study_id;
        CREATE TABLE user_course_modules AS SELECT 'u1' AS user_id, '11_101' AS module_id;
        CREATE TABLE teams AS SELECT 1 AS id, 'INF' AS code, 'Informática' AS name, true AS is_department, NULL::timestamp AS deleted_at;
        CREATE TABLE team_members AS SELECT 'u1' AS user_id, '1' AS team_id;
    ");

    $detailed = (new AcademicDataReader)->readDetailed('u1');

    expect(array_unique($detailed['_status']))->toBe(['study_types' => 'ok'])
        ->and(array_column([$detailed['study_types'][0], $detailed['studies'][0], $detailed['modules'][0], $detailed['teams'][0]], 'id'))
        ->toBe(['7', '11', '11_101', '1'])
        ->and((new AcademicDataReader)->read('u1')['department_ids'])->toBe(['1']);
});
