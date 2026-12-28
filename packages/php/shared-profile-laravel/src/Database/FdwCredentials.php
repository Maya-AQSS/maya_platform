<?php

declare(strict_types=1);

namespace Maya\Profile\Database;

use RuntimeException;

/**
 * Usuario y contraseña del FDW de cada catálogo (`database.fdw.<catálogo>`) para las migraciones.
 *
 * @internal
 */
final class FdwCredentials
{
    /**
     * @return array{0: string, 1: string} usuario y contraseña
     *
     * @throws RuntimeException si faltan fuera de `local`: migrar con las de desarrollo dejaría un
     *                          FDW que solo falla al consultarlo
     */
    public static function for(string $catalog): array
    {
        $username = (string) config("database.fdw.{$catalog}.username");
        $password = (string) config("database.fdw.{$catalog}.password");

        if (app()->environment('local')) {
            return [$username ?: 'maya', $password ?: 'secret'];
        }

        if ($username === '' || $password === '') {
            throw new RuntimeException(
                "Faltan database.fdw.{$catalog}.username o database.fdw.{$catalog}.password: solo hay valores por defecto en local.",
            );
        }

        return [$username, $password];
    }
}
