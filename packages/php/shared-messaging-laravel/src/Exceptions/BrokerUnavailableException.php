<?php

declare(strict_types=1);

namespace Maya\Messaging\Exceptions;

use RuntimeException;

/**
 * RabbitMQ falló hace unos segundos y no se vuelve a intentar hasta que pase la pausa
 * (`messaging.connection.cooldown`). Los publicadores la tratan como cualquier fallo del broker.
 */
final class BrokerUnavailableException extends RuntimeException {}
