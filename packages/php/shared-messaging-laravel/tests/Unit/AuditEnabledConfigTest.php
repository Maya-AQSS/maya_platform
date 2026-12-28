<?php

declare(strict_types=1);

it('solo apaga la auditoría con un valor explícito', function (?string $value, bool $expected) {
    $value === null ? putenv('MAYA_AUDIT_ENABLED') : putenv("MAYA_AUDIT_ENABLED={$value}");

    try {
        $config = require __DIR__.'/../../config/messaging.php';
    } finally {
        putenv('MAYA_AUDIT_ENABLED');
    }

    expect($config['audit_enabled'])->toBe($expected);
})->with([
    'sin definir' => [null, true],
    'true' => ['true', true],
    'vacío' => ['', true],
    'mal escrito' => ['ture', true],
    'false' => ['false', false],
    '0' => ['0', false],
    'off' => ['off', false],
]);
