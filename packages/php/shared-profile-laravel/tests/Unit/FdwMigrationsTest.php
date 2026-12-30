<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maya\Profile\Database\FdwCredentials;
use Maya\Profile\Migrations;
use Tests\Support\UsesPostgres;

// Las migraciones FDW con el `migrate` de Laravel y un PostgreSQL de verdad: lo que falla aquí no se
// ve capturando el SQL. No hace falta un Odoo: crear tablas foráneas y vistas no se conecta a él.

uses(UsesPostgres::class);

const PROFILE_VIEWS = [
    'users', 'teams', 'team_members', 'user_study_types', 'user_studies', 'user_course_modules',
    'study_types', 'studies', 'course_modules', 'user_resolved_permissions', 'languages',
];

/** PostgreSQL con el rol de una app y su configuración de FDW, en un entorno que no es local. */
function bootProfilePostgres(Tests\TestCase $test): void
{
    $test->setUpPostgres();
    $test->usePgAppRole();
    app()->detectEnvironment(fn () => 'staging');
    config(['database.connections.pgsql.username' => config('database.connections.pgsql_app.username')]);

    foreach (['users', 'teams', 'team_members', 'studies', 'course_modules', 'user_permissions'] as $catalog) {
        config(["database.fdw.{$catalog}" => [
            'host' => '127.0.0.1', 'port' => '5432', 'database' => 'maya_erp', 'username' => 'lector', 'password' => 'clave',
        ]]);
    }
}

/** @return list<string> */
function profileGroups(): array
{
    return [
        Migrations::teams(), Migrations::users(), Migrations::academicAssignments(),
        Migrations::academicCatalogs(), Migrations::userPermissions(), Migrations::languages(),
    ];
}

/** @param  list<string>  $paths */
function migrateProfile(array $paths, string $command = 'migrate', array $options = []): int
{
    return test()->artisan($command, ['--path' => $paths, '--realpath' => true] + $options)->run();
}

/** @return list<string> */
function missingViews(): array
{
    return array_values(array_filter(PROFILE_VIEWS, fn (string $view): bool => ! Schema::hasView($view)));
}

it('las migraciones de todos los grupos crean sus vistas', function (): void {
    bootProfilePostgres($this);

    migrateProfile(profileGroups());

    expect(missingViews())->toBe([]);
    $this->artisan('maya:fdw-check')->assertExitCode(0);
});

it('conservan las vistas aunque no se puedan ajustar los permisos', function (): void {
    bootProfilePostgres($this);
    config(['database.connections.pgsql.username' => 'l13_no_existe']);

    migrateProfile(profileGroups());

    expect(missingViews())->toBe([]);
});

it('se deshacen hasta users y se vuelven a aplicar sin perder nada', function (): void {
    bootProfilePostgres($this);
    migrateProfile(profileGroups());
    $steps = DB::table('migrations')->where('migration', '>=', '2026_05_19_000001')->count();

    migrateProfile(profileGroups(), 'migrate:rollback', ['--step' => $steps]);
    expect(missingViews())->toContain('users')->not->toContain('team_members');

    migrateProfile(profileGroups());
    expect(missingViews())->toBe([]);
});

it('fallan, sin quedar como aplicadas, si falta la extensión', function (string $group): void {
    bootProfilePostgres($this);
    DB::connection('pgsql')->statement('DROP EXTENSION postgres_fdw CASCADE');

    expect(fn () => migrateProfile([$group]))->toThrow(RuntimeException::class, 'Cannot activate postgres_fdw')
        ->and(DB::table('migrations')->count())->toBe(0);
})->with(fn () => profileGroups());

it('no dan por hecho el cambio a maya_apps si la tabla foránea no existe', function (): void {
    bootProfilePostgres($this);
    Schema::create('migrations', function ($table): void {
        $table->id();
        $table->string('migration');
        $table->integer('batch');
    });
    DB::table('migrations')->insert(['migration' => '2026_05_19_000001_create_users_foreign_table', 'batch' => 1]);

    expect(fn () => migrateProfile([Migrations::users()]))->toThrow(Illuminate\Database\QueryException::class, 'users_fdw')
        ->and(DB::table('migrations')->count())->toBe(1);
    $this->artisan('maya:fdw-check')->expectsOutputToContain('Falta «users»')->assertExitCode(1);
});

it('los grupos que usan odoo_server fallan solos, como dice Migrations', function (): void {
    bootProfilePostgres($this);

    expect(fn () => migrateProfile([Migrations::languages()]))
        ->toThrow(Illuminate\Database\QueryException::class, 'server "odoo_server" does not exist')
        ->and(DB::table('migrations')->count())->toBe(0);
});

// ─── Sin PostgreSQL ───────────────────────────────────────────────────────────

it('maya:fdw-check avisa de las vistas que faltan en los grupos aplicados, y solo en esos', function (): void {
    $this->artisan('maya:fdw-check')->assertExitCode(0);

    migrateProfile([Migrations::teams(), Migrations::languages()]);
    $this->artisan('maya:fdw-check')->assertExitCode(0);

    Schema::drop('team_members');
    $this->artisan('maya:fdw-check')
        ->expectsOutputToContain('Falta «team_members»')
        ->assertExitCode(1);
});

it('las credenciales por defecto son solo de local', function (): void {
    app()->detectEnvironment(fn () => 'local');
    expect(FdwCredentials::for('users'))->toBe(['maya', 'secret']);

    app()->detectEnvironment(fn () => 'production');
    expect(fn () => FdwCredentials::for('users'))->toThrow(RuntimeException::class, 'database.fdw.users.username');

    config(['database.fdw.users' => ['username' => 'lector', 'password' => '']]);
    expect(fn () => FdwCredentials::for('users'))->toThrow(RuntimeException::class);

    config(['database.fdw.users' => ['username' => 'lector', 'password' => 'clave']]);
    expect(FdwCredentials::for('users'))->toBe(['lector', 'clave']);
});
