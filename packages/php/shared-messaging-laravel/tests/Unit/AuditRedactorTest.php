<?php

declare(strict_types=1);

use Maya\Messaging\Support\AuditRedactor;

it('tapa las claves en cualquier nivel, sin distinguir mayúsculas', function (): void {
    expect(AuditRedactor::redact(['Token' => 'abc', 'n' => 1, 'ajustes' => ['smtp' => ['PASSWORD' => 'x', 'host' => 'h']]], ['token', 'password']))
        ->toBe(['Token' => '[REDACTED]', 'n' => 1, 'ajustes' => ['smtp' => ['PASSWORD' => '[REDACTED]', 'host' => 'h']]]);
});

it('tapa las claves dentro de un JSON en texto', function (string $json, string $esperado): void {
    expect(AuditRedactor::redact(['ajustes' => $json], ['token']))->toBe(['ajustes' => $esperado]);
})->with([
    'objeto' => ['{"token":"abc","vacio":{},"título":"Acta/1"}', '{"token":"[REDACTED]","vacio":{},"título":"Acta/1"}'],
    'lista' => ['[{"token":true}]', '[{"token":"[REDACTED]"}]'],
    'JSON dentro de JSON' => ['{"a":"{\"token\":\"abc\"}"}', '{"a":"{\"token\":\"[REDACTED]\"}"}'],
]);

it('tapa entero un JSON que PHP no puede leer', function (string $json): void {
    expect(AuditRedactor::redact(['ajustes' => $json], ['token']))->toBe(['ajustes' => '[REDACTED]']);
})->with([
    'demasiados niveles' => [str_repeat('[', 600).'{"token":"abc"}'.str_repeat(']', 600)],
    'un escape Unicode suelto' => ['{"a":"\ud800","token":"abc"}'],
    'una clave que empieza por un carácter nulo' => ['{"\u0000a":1,"token":"abc"}'],
    'texto que no es UTF-8' => ["{\"a\":\"\xB1\",\"token\":\"abc\"}"],
]);

it('no toca lo que no tiene nada que tapar', function (string $texto): void {
    expect(AuditRedactor::redact(['v' => $texto], ['token']))->toBe(['v' => $texto]);
})->with(['{"a": 1.0,  "b": {}}', '[nota] sin JSON', '', 'token']);

it('devuelve null y el payload sin claves tal cual', function (): void {
    expect(AuditRedactor::redact(null, ['token']))->toBeNull()
        ->and(AuditRedactor::redact(['token' => 'abc'], []))->toBe(['token' => 'abc']);
});
