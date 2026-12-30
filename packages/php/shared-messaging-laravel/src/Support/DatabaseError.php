<?php

declare(strict_types=1);

namespace Maya\Messaging\Support;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Lee los fallos de base de datos de quien guarda un mensaje.
 */
final class DatabaseError
{
    /** Clases de SQLSTATE que dependen del dato: valor no válido, restricción y límite de tamaño. */
    private const DATA_CLASSES = '/^(22|23|54)[0-9A-Z]{3}$/';

    /** El mismo dato fallaría igual en cada intento. */
    public static function isCausedByData(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException && preg_match(self::DATA_CLASSES, (string) $cause->getCode()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * La base no responde, se está parando o no admite más conexiones: el mensaje no tiene la culpa.
     */
    public static function isOutage(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException
                && (preg_match('/SQLSTATE\[(08\w{3}|57P0[1-3]|53300)\]/', $cause->getMessage()) === 1
                    || (new LostConnectionDetector)->causedByLostConnection($cause))) {
                return true;
            }
        }

        return false;
    }

    /**
     * El mensaje de la excepción sin los datos que se guardaban: los logs tienen otros lectores y
     * otra retención que la tabla de destino.
     */
    public static function messageWithoutValues(Throwable $e): string
    {
        $message = $e->getMessage();

        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                $message = str_replace($cause->getMessage(), self::summary($cause), $message);
            }
        }

        return $message;
    }

    private static function summary(PDOException $e): string
    {
        // QueryException añade al mensaje del driver el SQL con sus valores.
        $original = $e instanceof QueryException ? $e->getPrevious() ?? $e : $e;

        // PostgreSQL cita la fila en las líneas siguientes (DETAIL, CONTEXT) y, si el valor no es
        // válido (clase 22), también en la primera.
        $summary = explode("\n", $original->getMessage())[0];

        return (string) preg_replace('/^(SQLSTATE\[22\w{3}\]: [^:]+).*$/s', '$1', $summary);
    }
}
