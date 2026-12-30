<?php

declare(strict_types=1);

namespace Maya\Auth\Exceptions;

use RuntimeException;

/**
 * El token no vale: JwtMiddleware responde 401. Cualquier otra excepción al validarlo es una
 * avería (caché, BD, Keycloak) y responde 503.
 */
class InvalidTokenException extends RuntimeException
{
}
