<?php

declare(strict_types=1);

/*
 * Broker AMQP 0-9-1 mínimo para probar el paquete contra un socket real sin RabbitMQ.
 *
 *   php fake-broker.php ack,drop,nack,404
 *
 * Aplica una respuesta por mensaje recibido, en orden, y `ack` a los que sobren: `drop` corta la
 * conexión sin responder y `404` cierra el canal. Escribe el puerto en la primera línea y después
 * una línea JSON por mensaje.
 */

require __DIR__ . '/../../vendor/autoload.php';

use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPBufferReader;

$respuestas = explode(',', $argv[1] ?? 'ack');
$servidor = stream_socket_server('tcp://127.0.0.1:0');
echo explode(':', stream_socket_get_name($servidor, false))[1], "\n";

$leer = function ($socket, int $bytes): ?string {
    $datos = '';
    while (strlen($datos) < $bytes) {
        $trozo = fread($socket, $bytes - strlen($datos));
        if ($trozo === false || $trozo === '') {
            return null;
        }
        $datos .= $trozo;
    }

    return $datos;
};
$metodo = fn ($socket, int $canal, int $clase, int $id, string $args = '') => fwrite(
    $socket,
    pack('CnN', 1, $canal, 4 + strlen($args)) . pack('nn', $clase, $id) . $args . "\xCE",
);

while ($socket = stream_socket_accept($servidor, -1)) {
    if ($leer($socket, 8) === null) {
        continue;
    }
    $metodo($socket, 0, 10, 10, pack('CCN', 0, 9, 0) . pack('N', 8) . 'AMQPLAIN' . pack('N', 5) . 'en_US');
    $etiqueta = 0;
    $mensaje = [];

    while (($cabecera = $leer($socket, 7)) !== null) {
        ['tipo' => $tipo, 'canal' => $canal, 'largo' => $largo] = unpack('Ctipo/ncanal/Nlargo', $cabecera);
        $cuerpo = substr((string) $leer($socket, $largo + 1), 0, -1);

        if ($tipo === 1) {
            ['clase' => $clase, 'id' => $id] = unpack('nclase/nid', $cuerpo);
            match ([$clase, $id]) {
                [10, 11] => $metodo($socket, 0, 10, 30, pack('nNn', 0, 131072, 60)),
                [10, 40] => $metodo($socket, 0, 10, 41, "\0"),
                [10, 50] => $metodo($socket, 0, 10, 51),
                [20, 10] => $metodo($socket, $canal, 20, 11, pack('N', 0)),
                [20, 40] => $metodo($socket, $canal, 20, 41),
                [85, 10] => $metodo($socket, $canal, 85, 11),
                default => null,
            };
            if ([$clase, $id] === [60, 40]) {
                $argumentos = new AMQPBufferReader(substr($cuerpo, 6));
                $mensaje = ['exchange' => $argumentos->read_shortstr(), 'routing_key' => $argumentos->read_shortstr()];
            }
            continue;
        }

        if ($tipo === 2) {
            $propiedades = new AMQPMessage();
            $propiedades->load_properties(new AMQPBufferReader(substr($cuerpo, 12)));
            $mensaje += ['message_id' => $propiedades->get('message_id'), 'pendiente' => unpack('J', $cuerpo, 4)[1], 'body' => ''];
        } elseif ($tipo === 3) {
            $mensaje['body'] .= $cuerpo;
        }

        if ($tipo === 8 || strlen($mensaje['body']) < $mensaje['pendiente']) {
            continue;
        }

        unset($mensaje['pendiente']);
        echo json_encode($mensaje), "\n";
        $etiqueta++;

        switch (array_shift($respuestas) ?? 'ack') {
            case 'drop':
                break 2;
            case 'nack':
                $metodo($socket, $canal, 60, 120, pack('JC', $etiqueta, 0));
                break;
            case '404':
                $metodo($socket, $canal, 20, 40, pack('n', 404) . "\x09NOT_FOUND" . pack('nn', 60, 40));
                break;
            default:
                $metodo($socket, $canal, 60, 80, pack('JC', $etiqueta, 0));
        }
    }

    fclose($socket);
}
