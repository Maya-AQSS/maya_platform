<?php

namespace Maya\Messaging\Logging;

use BackedEnum;
use DateTimeZone;
use Maya\Messaging\Publishers\LogPublisher;
use Maya\Messaging\Support\LocalLog;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Stringable;
use Throwable;

/**
 * Monolog handler that forwards every log record to the maya.logs exchange.
 *
 * Wired via config/logging.php as a custom driver. The level mapping is
 * defined in config/messaging.php (logging.map_levels) — PSR log levels
 * collapse into the 5 severities of the maya.logs contract.
 */
class RabbitMQLogHandler extends AbstractProcessingHandler
{
    /**
     * @param array<string,string> $levelMap PSR level name → maya severity
     */
    public function __construct(
        private readonly LogPublisher $publisher,
        private readonly array $levelMap,
        int|string|Level $level = Level::Warning,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        $psrLevel = strtolower($record->level->getName());
        $severity = $this->levelMap[$psrLevel] ?? 'other';

        $context = $record->context;
        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        $file = null;
        $line = null;
        $errorCode = $this->errorCodeToString($context['error_code'] ?? null);
        if ($errorCode !== null) {
            unset($context['error_code']);
        }

        if ($exception instanceof Throwable) {
            $file = $exception->getFile();
            $line = $exception->getLine();
            $context['trace'] = $this->shortTrace($exception);
            $errorCode = $errorCode ?? get_class($exception);
        }

        try {
            $this->publisher->publish(
                severity: $severity,
                message: $record->message,
                errorCode: $errorCode,
                file: $file,
                line: $line,
                metadata: $context,
                occurredAt: $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
            );
        } catch (Throwable $e) {
            // Never let logging break the app.
            LocalLog::write('error', 'log.publish_failed', [
                'error' => $e->getMessage(),
                'message' => $record->message,
            ]);
        }
    }

    /**
     * `error_code` llega de cualquier `Log::error(..., ['error_code' => ...])`: un entero o un enum
     * valen; lo que no se puede pasar a texto se queda en los metadatos.
     */
    private function errorCodeToString(mixed $code): ?string
    {
        if ($code instanceof BackedEnum) {
            $code = $code->value;
        }

        return is_scalar($code) || $code instanceof Stringable ? (string) $code : null;
    }

    private function shortTrace(Throwable $exception): string
    {
        $lines = explode("\n", $exception->getTraceAsString());
        return implode("\n", array_slice($lines, 0, 12));
    }
}
