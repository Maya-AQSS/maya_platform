<?php

declare(strict_types=1);

namespace Maya\Auth\Exceptions;

/**
 * Un token nuestro que solo falla por la caducidad.
 */
class ExpiredTokenException extends InvalidTokenException
{
}
