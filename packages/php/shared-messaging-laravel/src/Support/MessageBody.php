<?php

declare(strict_types=1);

namespace Maya\Messaging\Support;

/**
 * Cuerpo JSON de un mensaje, con el texto que nadie podría guardar ya corregido: lo que no es UTF-8
 * se sustituye y los caracteres nulos, que PostgreSQL rechaza, se quitan.
 */
final class MessageBody
{
    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws \JsonException
     */
    public static function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        // Se avanza de escape en escape: en `\\u0000` lo escapado es la barra, no un carácter nulo.
        return str_contains($json, '\u0000')
            ? (string) preg_replace('/(\\\\(?!u0000).)|\\\\u0000/s', '$1', $json)
            : $json;
    }

    /**
     * Nombres de los campos, para el log. Los escribe quien publica: solo salen los que parecen un
     * nombre de campo, y del resto, cuántos son.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    public static function fieldNames(array $payload): array
    {
        $names = array_slice(array_values(array_filter(
            array_keys($payload),
            static fn (int|string $name): bool => preg_match('/^[a-z_][a-z0-9_]{0,39}$/iD', (string) $name) === 1,
        )), 0, 30);
        $others = count($payload) - count($names);

        return $others > 0 ? [...$names, "(otros: {$others})"] : $names;
    }
}
