<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maya\Profile\Repositories\Readers\AcademicDataReader;
use Maya\Profile\Repositories\Resolvers\FdwEnrichedJwtResolver;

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
        ['id' => '1', 'code' => 'INF', 'name' => 'Informática', 'is_department' => '1', 'deleted_at' => null],
        ['id' => '2', 'code' => 'TIC', 'name' => 'Equipo TIC', 'is_department' => '0', 'deleted_at' => null],
    ]);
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

    expect($first['teams'])->toBe([
        ['id' => '1', 'code' => 'INF', 'name' => 'Informática', 'is_department' => true],
        ['id' => '2', 'code' => 'TIC', 'name' => 'Equipo TIC', 'is_department' => false],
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
