<?php

declare(strict_types=1);

it('la auditoría y las confirmaciones solo se apagan con un valor explícito', function (string $variable, Closure $read, ?string $value, bool $expected) {
    putenv($value === null ? $variable : "{$variable}={$value}");

    try {
        $config = require __DIR__.'/../../config/messaging.php';
    } finally {
        putenv($variable);
    }

    expect($read($config))->toBe($expected);
})->with([
    'auditoría' => ['MAYA_AUDIT_ENABLED', fn (array $config) => $config['audit_enabled']],
    'confirmaciones' => ['MAYA_MESSAGING_CONFIRM', fn (array $config) => $config['publish']['confirm']],
])->with([
    'sin definir' => [null, true],
    'true' => ['true', true],
    'vacío' => ['', true],
    'un espacio' => [' ', true],
    'null' => ['null', true],
    'mal escrito' => ['ture', true],
    'false' => ['false', false],
    'false con espacios' => [' False ', false],
    '0' => ['0', false],
    'off' => ['off', false],
]);
