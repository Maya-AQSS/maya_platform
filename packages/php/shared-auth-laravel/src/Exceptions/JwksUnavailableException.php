<?php

declare(strict_types=1);

namespace Maya\Auth\Exceptions;

use RuntimeException;

/**
 * No se han podido obtener las claves de Keycloak, así que no se sabe si el token vale.
 */
class JwksUnavailableException extends RuntimeException
{
}
