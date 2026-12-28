<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Maya\Http\Filters\DateRangeFilter;

it('incluye el último segundo del día cuando el final es solo una fecha', function (): void {
    [$from, $to] = DateRangeFilter::normalize('2026-03-01', '2026-03-31');

    expect($from)->toBe('2026-03-01T00:00:00+00:00')
        ->and($to)->toBe('2026-03-31T23:59:59.999999+00:00');
});

it('pasa a UTC y conserva la precisión de una fecha con hora', function (): void {
    expect(DateRangeFilter::normalize('2026-03-01T10:00:00+02:00', '2026-03-01T10:00:00.250+02:00'))
        ->toBe(['2026-03-01T08:00:00+00:00', '2026-03-01T08:00:00.250000+00:00']);
});

it('deja en null los extremos vacíos', function (): void {
    expect(DateRangeFilter::normalize(null, ' '))->toBe([null, null]);
});

it('rechaza un rango invertido o una fecha que no lo es', function (?string $from, ?string $to, string $field): void {
    expect(fn () => DateRangeFilter::normalize($from, $to, 'desde', 'hasta'))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));
})->with([
    ['2026-03-02', '2026-03-01', 'hasta'],
    ['no es una fecha', null, 'desde'],
]);
