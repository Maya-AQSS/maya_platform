<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** Arranca {@see fake-broker.php} en otro proceso y recoge lo que recibe. */
final class FakeBroker
{
    public readonly int $port;

    /** @var resource */
    private $process;

    /** @var resource */
    private $output;

    /** @param  string  ...$responses  ack, nack, drop, 404 o return; una por mensaje */
    public function __construct(string ...$responses)
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fake-broker.php', implode(',', $responses ?: ['ack'])],
            [1 => ['pipe', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new RuntimeException('No se pudo arrancar el broker de prueba.');
        }

        $this->process = $process;
        $this->output = $pipes[1];
        $this->port = (int) fgets($this->output);
    }

    /** @return array{exchange: string, routing_key: string, message_id: string, user_id: string, body: string} */
    public function next(): array
    {
        return json_decode((string) fgets($this->output), true, flags: JSON_THROW_ON_ERROR);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
