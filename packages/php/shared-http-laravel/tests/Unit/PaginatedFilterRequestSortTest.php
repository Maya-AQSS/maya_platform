<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\In;
use Maya\Http\Data\FilterDto;
use Maya\Http\Http\Requests\PaginatedFilterRequest;

/** Subclase sin whitelist (retrocompatible). */
class NoWhitelistRequest extends PaginatedFilterRequest
{
    protected function filterRules(): array
    {
        return [];
    }
}

/** Subclase con whitelist de columnas ordenables. */
class WhitelistedSortRequest extends PaginatedFilterRequest
{
    protected function filterRules(): array
    {
        return [];
    }

    protected function allowedSortFields(): array
    {
        return ['name', 'created_at'];
    }
}

function makeReq(string $class, array $query): PaginatedFilterRequest
{
    /** @var PaginatedFilterRequest $req */
    $req = $class::create('/', 'GET', $query);

    return $req;
}

// ─── rules(): la whitelist añade Rule::in; sin whitelist no ──────────────────

it('does not add an In rule on sort_by when no whitelist is declared', function () {
    $rules = makeReq(NoWhitelistRequest::class, [])->rules();
    $hasIn = collect($rules['sort_by'])->contains(fn ($r) => $r instanceof In);
    expect($hasIn)->toBeFalse();
});

it('adds an In rule on sort_by when a whitelist is declared', function () {
    $rules = makeReq(WhitelistedSortRequest::class, [])->rules();
    $hasIn = collect($rules['sort_by'])->contains(fn ($r) => $r instanceof In);
    expect($hasIn)->toBeTrue();
});

// ─── getSortBy(): defensa en profundidad ─────────────────────────────────────

it('returns the column when it is in the whitelist', function () {
    expect(makeReq(WhitelistedSortRequest::class, ['sort_by' => 'name'])->getSortBy())->toBe('name');
});

it('returns null when sort_by is outside the whitelist (column injection guard)', function () {
    expect(makeReq(WhitelistedSortRequest::class, ['sort_by' => 'password; DROP TABLE'])->getSortBy())->toBeNull();
});

it('returns null when sort_by is absent', function () {
    expect(makeReq(WhitelistedSortRequest::class, [])->getSortBy())->toBeNull();
});

it('returns the raw value when no whitelist is declared (backward compatible)', function () {
    expect(makeReq(NoWhitelistRequest::class, ['sort_by' => 'anything'])->getSortBy())->toBe('anything');
});

// ─── Parámetros vacíos o con otra forma ──────────────────────────────────────

it('usa el orden por defecto cuando sort_dir llega vacío', function () {
    Route::get('/api/listado', fn (NoWhitelistRequest $request) => ['dir' => FilterDto::fromRequest($request)->sortDir]);

    $this->getJson('/api/listado?sort_dir=')->assertOk()->assertExactJson(['dir' => 'desc']);
    $this->getJson('/api/listado?sort_dir=asc')->assertOk()->assertExactJson(['dir' => 'asc']);
});

it('responde 422 cuando un parámetro de texto llega como lista', function (string $field) {
    Route::get('/api/listado', fn (NoWhitelistRequest $request) => ['search' => FilterDto::fromRequest($request)->search]);

    $this->getJson("/api/listado?{$field}[]=x")->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->getJson('/api/listado?search=x')->assertOk()->assertExactJson(['search' => 'x']);
})->with(['search', 'sort_dir', 'sort_by']);
