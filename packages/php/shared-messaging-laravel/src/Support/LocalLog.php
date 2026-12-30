<?php

declare(strict_types=1);

namespace Maya\Messaging\Support;

use Illuminate\Support\Facades\Log;
use Maya\Messaging\Logging\RabbitMQLogChannel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Log para los avisos de la propia mensajería: nunca pasa por RabbitMQ ni lanza.
 *
 * Con `rabbit` en LOG_STACK, avisar por el canal por defecto de que RabbitMQ falla provoca otra
 * publicación fallida, y así en bucle. Se usa `messaging.logging.fallback_channel` o, si no está
 * definido, el canal por defecto de la app sin sus canales RabbitMQ (`stderr,rabbit` → `stderr`).
 * Si no queda ninguno, el log de errores de PHP.
 */
final class LocalLog
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        try {
            self::logger()->log($level, $message, $context);
        } catch (Throwable $e) {
            // `STDERR` no existe en PHP-FPM; error_log() funciona en cualquier SAPI.
            error_log(sprintf(
                '[maya-messaging] %s: %s %s (log local no disponible: %s)',
                $level,
                $message,
                json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                $e->getMessage(),
            ));
        }
    }

    /**
     * Nivel para guardar en local un evento de `maya.logs` que no se pudo publicar: el suyo. Con
     * LOG_LEVEL=error, un `warning` se descartaría.
     */
    public static function levelFor(string $severity): string
    {
        return match ($severity) {
            'critical' => 'critical',
            'high'     => 'error',
            default    => 'warning',
        };
    }

    private static function logger(): LoggerInterface
    {
        $channel = config('messaging.logging.fallback_channel') ?: config('logging.default') ?? 'null';
        $channels = self::withoutRabbit($channel);

        return $channels === [] ? Log::build(['driver' => 'errorlog']) : Log::stack($channels);
    }

    /**
     * @return list<string>
     */
    private static function withoutRabbit(string $channel): array
    {
        $channel = trim($channel);
        $config = config('logging.channels')[$channel] ?? [];

        if (($config['driver'] ?? null) === 'stack') {
            $channels = $config['channels'] ?? [];

            return array_merge(...array_map(
                self::withoutRabbit(...),
                array_values(is_string($channels) ? explode(',', $channels) : $channels),
            ));
        }

        return is_a($config['via'] ?? null, RabbitMQLogChannel::class, true) ? [] : [$channel];
    }
}
