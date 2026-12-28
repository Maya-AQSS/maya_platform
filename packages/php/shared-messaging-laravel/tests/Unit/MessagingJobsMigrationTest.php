<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('al deshacerse no borra tablas de la app', function (): void {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    Schema::create('failed_jobs', function ($table): void {
        $table->id();
        $table->string('uuid');
    });
    DB::table('failed_jobs')->insert(['uuid' => 'de-la-app']);
    $migracion = require __DIR__ . '/../../database/migrations/2026_05_07_000000_create_messaging_jobs_table.php';

    $migracion->up();
    $migracion->down();
    $migracion->up();

    expect(DB::table('failed_jobs')->value('uuid'))->toBe('de-la-app')
        ->and(Schema::hasTable('jobs'))->toBeTrue();
});
