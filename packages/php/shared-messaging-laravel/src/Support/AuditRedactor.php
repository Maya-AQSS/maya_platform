<?php

declare(strict_types=1);

namespace Maya\Messaging\Support;

/**
 * Redacts sensitive fields from audit payloads before publishing.
 *
 * Usage:
 *   $safe = AuditRedactor::redact($payload, ['password', 'token', 'secret']);
 */
final class AuditRedactor
{
    private const REDACTED = '[REDACTED]';

    /**
     * Returns a copy of $payload with the listed keys replaced by '[REDACTED]'.
     * Operates recursively on nested arrays and on JSON strings (a raw `json` column).
     *
     * @param  array<string, mixed>|null  $payload
     * @param  list<string>               $sensitiveKeys  case-insensitive field names
     * @return array<string, mixed>|null
     */
    public static function redact(?array $payload, array $sensitiveKeys): ?array
    {
        if ($payload === null || $sensitiveKeys === []) {
            return $payload;
        }

        return self::redactValue($payload, array_map('strtolower', $sensitiveKeys));
    }

    /**
     * @param  list<string>  $lowerKeys
     */
    private static function redactValue(mixed $value, array $lowerKeys): mixed
    {
        if (is_string($value)) {
            return self::redactJson($value, $lowerKeys);
        }

        if (! is_array($value) && ! $value instanceof \stdClass) {
            return $value;
        }

        $result = [];
        foreach ((array) $value as $key => $item) {
            $result[$key] = in_array(strtolower((string) $key), $lowerKeys, true)
                ? self::REDACTED
                : self::redactValue($item, $lowerKeys);
        }

        return is_array($value) ? $result : (object) $result;
    }

    /**
     * @param  list<string>  $lowerKeys
     */
    private static function redactJson(string $value, array $lowerKeys): string
    {
        if (! in_array(ltrim($value)[0] ?? '', ['{', '['], true)) {
            return $value;
        }

        $decoded = json_decode($value);

        // Es JSON, pero PHP no lo puede leer (demasiados niveles, un escape roto): no se sabe qué lleva.
        if (! in_array(json_last_error(), [JSON_ERROR_NONE, JSON_ERROR_SYNTAX], true)) {
            return self::REDACTED;
        }

        $redacted = self::redactValue($decoded, $lowerKeys);

        return serialize($redacted) === serialize($decoded)
            ? $value
            : json_encode($redacted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
