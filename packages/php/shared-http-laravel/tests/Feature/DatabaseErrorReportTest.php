<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Support\Facades\Log;
use Maya\Http\Exceptions\JsonExceptionRenderer;

/** Mensaje tal como lo da PostgreSQL: la fila va en la segunda línea. */
function pgDriverError(): PDOException
{
    return new PDOException(
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"personas_dni_key\"\n"
        .'DETAIL:  Key (dni)=(00000000T) already exists.',
    );
}

beforeEach(function (): void {
    JsonExceptionRenderer::register(new Exceptions($this->app->make(ExceptionHandler::class)));
});

it('registra el error de base de datos sin la fila que cita PostgreSQL', function (): void {
    $error = new UniqueConstraintViolationException(
        'pgsql', 'insert into personas (dni) values (?)', ['00000000T'], pgDriverError(), maskBindings: true,
    );
    $trace = $error->getTraceAsString();
    $logged = null;
    Log::shouldReceive('error')->once()->andReturnUsing(function (string $message, array $context) use (&$logged) {
        $logged = [$message, $context['exception']];
    });

    $this->app->make(ExceptionHandler::class)->report($error);

    [$message, $exception] = $logged;
    expect($message)->toContain('personas_dni_key')->toContain('insert into personas')->not->toContain('00000000T')
        ->and((string) $exception)->not->toContain('00000000T')
        ->and($exception)->toBe($error)
        ->and($exception->getTraceAsString())->toBe($trace);
});

it('no toca un error de una sola línea', function (): void {
    $error = new QueryException('sqlite', 'select 1', [], new PDOException('no such table: personas'));
    $message = $error->getMessage();
    Log::shouldReceive('error')->once();

    $this->app->make(ExceptionHandler::class)->report($error);

    expect($error->getMessage())->toBe($message);
});
