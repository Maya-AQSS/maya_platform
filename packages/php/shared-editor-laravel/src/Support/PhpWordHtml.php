<?php

declare(strict_types=1);

namespace Maya\Editor\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\XPath;
use RuntimeException;

/**
 * Adapta HTML a lo que admite el lector de PhpWord.
 *
 * PhpWord espera XML (un `<br>` sin cerrar le impide leer el documento entero),
 * lanza una excepción con algunos anidamientos y descarga por su cuenta cualquier
 * `<img>`. Aquí solo pasan las imágenes incrustadas ({@see EmbeddedImage}); las
 * demás quedan como enlace o texto alternativo.
 *
 * @internal
 */
final class PhpWordHtml
{
    /** @var list<string> */
    private array $imageFiles = [];

    /**
     * PhpWord lee los ficheros de las imágenes al guardar: hay que llamar a
     * `deleteImageFiles()` después, no antes.
     */
    public function convert(string $html): string
    {
        $document = HTMLDocument::createFromString(
            '<!DOCTYPE html><body>'.$html,
            LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS,
            'UTF-8',
        );
        $body = $document->getElementsByTagName('body')->item(0);
        if ($body === null) {
            throw new RuntimeException('Unable to parse the HTML for .docx export.');
        }
        $xpath = new XPath($document);

        foreach ($this->select($xpath, '//img') as $image) {
            $this->embedOrReplace($image);
        }
        foreach ($this->select($xpath, '//input[@checked]') as $input) {
            $input->setAttribute('checked', 'true');
        }
        foreach ($this->select($xpath, '//pre') as $pre) {
            $this->keepLines($pre);
        }
        $this->fixNesting($xpath);

        $content = '';
        foreach ($body->childNodes as $node) {
            $content .= $document->saveXml($node);
        }

        // Caracteres que XML 1.0 no admite, ni siquiera escapados.
        return (string) preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            $content,
        );
    }

    public function deleteImageFiles(): void
    {
        foreach ($this->imageFiles as $file) {
            @unlink($file);
        }
        $this->imageFiles = [];
    }

    private function embedOrReplace(Element $image): void
    {
        $src = (string) $image->getAttribute('src');
        $file = $this->embeddedImageFile($src);
        if ($file !== null) {
            $image->setAttribute('src', $file);

            return;
        }

        $alt = trim((string) $image->getAttribute('alt'));
        if (preg_match('/^https?:/i', $src) !== 1) {
            $image->replaceWith($alt);

            return;
        }
        $link = $this->element($image, 'a');
        $link->setAttribute('href', $src);
        $link->textContent = $alt !== '' ? $alt : $src;
        $image->replaceWith($link);
    }

    private function embeddedImageFile(string $src): ?string
    {
        $image = EmbeddedImage::fromDataUri($src);
        // PhpWord no lee WebP.
        if ($image === null || $image->type === IMAGETYPE_WEBP) {
            return null;
        }

        $file = tempnam(sys_get_temp_dir(), 'maya-docx-img-');
        if ($file === false) {
            throw new RuntimeException('Unable to allocate temp file for a .docx image.');
        }
        $this->imageFiles[] = $file;
        file_put_contents($file, $image->contents);

        return $file;
    }

    /** PhpWord borra los saltos de línea del texto y no conoce `<pre>`. */
    private function keepLines(Element $pre): void
    {
        $lines = explode("\n", rtrim((string) $pre->textContent, "\n"));
        $paragraph = $this->element($pre, 'p');
        foreach ($lines as $number => $line) {
            if ($number > 0) {
                $paragraph->append($this->element($pre, 'br'));
            }
            $paragraph->append($line);
        }
        $pre->replaceWith($paragraph);
    }

    private function fixNesting(XPath $xpath): void
    {
        // PhpWord ignora estos contenedores y, dentro de una celda o de un punto
        // de lista, no admite los bloques que llevan.
        $wrappers = '[self::blockquote or self::aside or self::div or self::figure]';
        foreach ($this->select($xpath, '//li//*'.$wrappers.' | //td//*'.$wrappers.' | //th//*'.$wrappers) as $wrapper) {
            $wrapper->replaceWith(...iterator_to_array($wrapper->childNodes, false));
        }

        // Una tabla no cabe en un punto de lista: sale detrás de la lista más externa. Empieza por la
        // última para que varias conserven el orden.
        $tables = $this->select($xpath, '//table[ancestor::*[self::li or self::table][1][self::li]]');
        foreach (array_reverse($tables) as $table) {
            $list = null;
            for ($node = $table->parentElement; $node !== null && $node->localName !== 'table'; $node = $node->parentElement) {
                if (in_array($node->localName, ['li', 'ul', 'ol'], true)) {
                    $list = $node;
                }
            }
            $list?->after($table);
        }

        // El punto de lista es un solo párrafo de Word: sus bloques saldrían pegados.
        $blocks = '//li/*[self::p or self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]';
        foreach ($this->select($xpath, $blocks.'[preceding-sibling::node()[normalize-space()]]') as $block) {
            $block->before($this->element($block, 'br'));
        }
    }

    /** Sin espacio de nombres, como el resto del árbol: PhpWord busca con XPath sin prefijo. */
    private function element(Element $sibling, string $name): Element
    {
        return $sibling->ownerDocument->createElementNS(null, $name);
    }

    /**
     * @return list<Element>
     */
    private function select(XPath $xpath, string $expression): array
    {
        return iterator_to_array($xpath->query($expression), false);
    }
}
