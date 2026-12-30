<?php

declare(strict_types=1);

use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Jobs\RetryAmqpPublishJob;
use Maya\Messaging\Support\MessageBody;

it('quita los caracteres nulos, también en las claves', function (mixed $valor, mixed $esperado): void {
    expect(json_decode(MessageBody::encode(['v' => $valor]), true, flags: JSON_THROW_ON_ERROR))->toBe(['v' => $esperado]);
})->with([
    'en un texto' => ["a\0b\0\0", 'ab'],
    'en una clave' => [["\0clave" => ['x' => "\0"]], ['clave' => ['x' => '']]],
    'detrás de una barra' => ["\\\0", '\\'],
    'en un objeto' => [new class implements JsonSerializable {
        public function jsonSerialize(): string
        {
            return "a\0b";
        }
    }, 'ab'],
]);

it('no toca un texto que habla de caracteres nulos', function (string $texto): void {
    expect(json_decode(MessageBody::encode(['v' => $texto]), true))->toBe(['v' => $texto]);
})->with(['\u0000', '\\\\u0000', '{"a":"\u0000"}', '"\n\u0000"']);

it('un reintento con caracteres nulos también se puede encolar', function (): void {
    $broker = Mockery::mock(MessagePublisher::class);
    $broker->shouldReceive('publish')->once()->withArgs(fn (...$args): bool => json_encode($args[2]) === '{"metadata":{"clave":"ab"}}');

    (new RetryAmqpPublishJob('maya.audit', 'a.b.c', ['metadata' => ["\0clave" => "a\0b"]]))->handle($broker);
});

it('al log van los nombres de campo reconocibles y, del resto, cuántos hay', function (): void {
    $payload = ['action' => 1, 'entity_id' => 2, '99999999R' => 3, 'ana@example.org' => 4, "a\n" => 5, str_repeat('a', 41) => 6, 7 => 7, '' => 8];

    expect(MessageBody::fieldNames($payload))->toBe(['action', 'entity_id', '(otros: 6)'])
        ->and(MessageBody::fieldNames(['action' => 1]))->toBe(['action'])
        ->and(MessageBody::fieldNames([]))->toBe([])
        ->and(MessageBody::fieldNames(array_fill_keys(array_map(fn (int $n): string => "campo_{$n}", range(1, 5000)), 1)))
        ->toHaveCount(31)->toContain('(otros: 4970)');
});
