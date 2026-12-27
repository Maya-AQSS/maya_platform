<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Maya\Profile\Controllers\LanguageController;
use Maya\Profile\Dtos\LanguageDto;
use Maya\Profile\Repositories\Readers\LanguageReader;

function createLanguagesTable(): void
{
    Schema::create('languages', function ($table): void {
        $table->string('code');
        $table->string('name');
        $table->boolean('is_default');
    });
}

function seedLanguages(): void
{
    createLanguagesTable();
    DB::table('languages')->insert([
        ['code' => 'en', 'name' => 'English', 'is_default' => false],
        ['code' => 'va', 'name' => 'Valencià', 'is_default' => true],
    ]);
}

it('devuelve los mismos LanguageDto al leer de la vista y al leer de la caché', function (): void {
    seedLanguages();
    $expected = [
        new LanguageDto('va', 'Valencià', true),
        new LanguageDto('en', 'English', false),
    ];

    $first = (new LanguageReader)->active();
    DB::table('languages')->delete();
    $second = (new LanguageReader)->active();

    expect($first)->toEqual($expected)
        ->and($second)->toEqual($expected);
});

it('guarda en caché solo arrays y escalares', function (): void {
    seedLanguages();

    (new LanguageReader)->active();

    expect(Cache::get('languages:active:v2'))->toBe([
        ['code' => 'va', 'name' => 'Valencià', 'is_default' => true],
        ['code' => 'en', 'name' => 'English', 'is_default' => false],
    ]);
});

it('ignora la entrada con objetos que dejó una versión anterior del paquete', function (): void {
    seedLanguages();
    Cache::put('languages:active', [new LanguageDto('xx', 'Antiguo', true)], 300);

    expect((new LanguageReader)->active())->toEqual([
        new LanguageDto('va', 'Valencià', true),
        new LanguageDto('en', 'English', false),
    ]);
});

it('sirve desde la caché los idiomas por defecto si la vista está vacía', function (): void {
    createLanguagesTable();

    $first = (new LanguageReader)->active();
    $second = (new LanguageReader)->active();

    expect(array_column($first, 'code'))->toBe(['es', 'va', 'en'])
        ->and($second)->toEqual($first);
});

it('degrada a los idiomas por defecto si no existe la vista', function (): void {
    expect(array_column((new LanguageReader)->active(), 'code'))->toBe(['es', 'va', 'en']);
});

it('GET /languages responde lo mismo en la segunda petición', function (): void {
    seedLanguages();
    Route::get('/languages', [LanguageController::class, 'index']);
    $data = [
        ['code' => 'va', 'name' => 'Valencià', 'is_default' => true],
        ['code' => 'en', 'name' => 'English', 'is_default' => false],
    ];

    $this->getJson('/languages')->assertOk()->assertExactJson(['data' => $data]);
    $this->getJson('/languages')->assertOk()->assertExactJson(['data' => $data]);
});
