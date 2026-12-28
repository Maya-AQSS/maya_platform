<?php

declare(strict_types=1);

namespace Maya\Editor\Support;

/**
 * Imagen incrustada (`data:` en base64) cuyo contenido es de verdad PNG, JPEG, GIF o WebP.
 *
 * El tipo que declara no basta: lo escribe quien edita el documento, y un SVG puede cargar otros
 * recursos desde el servidor que lo dibuja.
 *
 * @internal
 */
final class EmbeddedImage
{
    private const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

    private function __construct(
        public readonly string $contents,
        public readonly int $type,
    ) {}

    public static function fromDataUri(string $src): ?self
    {
        if (preg_match('#^data:image/[^,]*;base64,#i', $src, $prefix) !== 1) {
            return null;
        }
        $contents = base64_decode(substr($src, strlen($prefix[0])), true);
        $type = $contents === false ? null : (@getimagesizefromstring($contents)[2] ?? null);

        return in_array($type, self::TYPES, true) ? new self($contents, $type) : null;
    }

    public function toDataUri(): string
    {
        return 'data:'.image_type_to_mime_type($this->type).';base64,'.base64_encode($this->contents);
    }
}
