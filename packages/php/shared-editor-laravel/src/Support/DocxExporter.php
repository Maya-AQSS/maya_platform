<?php

declare(strict_types=1);

namespace Maya\Editor\Support;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use RuntimeException;

/**
 * HTML → .docx export via phpoffice/phpword.
 *
 * Security:
 *   - XXE: PHP 8 (libxml ≥ 2.9) no carga entidades externas salvo que se pida
 *     con LIBXML_NOENT, y PhpWord no lo pide.
 *   - Imágenes: solo entran las incrustadas (`data:image/*`). El servidor no
 *     descarga URL ni lee ficheros; quien quiera sus imágenes en el .docx las
 *     incrusta antes en el HTML.
 *   - Caller is responsible for the HTML having already been sanitised
 *     (typically by `TiptapHtmlRenderer` + DOMPurify).
 *
 * Optional dependency: `phpoffice/phpword`. If absent at runtime, the
 * exporter throws a `RuntimeException` with a clear install hint instead
 * of a confusing class-not-found.
 */
final class DocxExporter
{
    /**
     * Render the given HTML to a .docx binary string.
     */
    public static function export(string $html, string $title = 'Document'): string
    {
        if (! class_exists(PhpWord::class)) {
            throw new RuntimeException(
                'phpoffice/phpword is required for DocxExporter — run `composer require phpoffice/phpword`.',
            );
        }

        $prevLoaderState = libxml_use_internal_errors(true);
        // Sin escape, un `&` o un `<` en el texto genera un document.xml mal formado.
        $prevEscaping = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        $source = new PhpWordHtml();

        try {
            $word = new PhpWord();
            $word->getDocInfo()->setTitle($title);
            $section = $word->addSection();
            // PhpWord parses a subset of HTML; CSS is ignored, but inline
            // tags (strong, em, table, ul/ol/li, img, a) are honoured.
            Html::addHtml($section, $source->convert($html), false, false);
            self::allowCellWrap($section);

            $writer = IOFactory::createWriter($word, 'Word2007');
            $tmp = tempnam(sys_get_temp_dir(), 'maya-docx-');
            if ($tmp === false) {
                throw new RuntimeException('Unable to allocate temp file for .docx export.');
            }
            try {
                $writer->save($tmp);
                $bin = file_get_contents($tmp);
                if ($bin === false) {
                    throw new RuntimeException('Unable to read generated .docx file.');
                }
                return $bin;
            } finally {
                @unlink($tmp);
            }
        } finally {
            $source->deleteImageFiles();
            Settings::setOutputEscapingEnabled($prevEscaping);
            libxml_clear_errors();
            libxml_use_internal_errors($prevLoaderState);
        }
    }

    /**
     * PhpWord 1.4 marca `noWrap` en todas las celdas: el texto largo no salta de
     * línea y la tabla se sale de la página.
     */
    private static function allowCellWrap(AbstractContainer $container): void
    {
        foreach ($container->getElements() as $element) {
            if ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    foreach ($row->getCells() as $cell) {
                        $cell->getStyle()->setNoWrap(false);
                        self::allowCellWrap($cell);
                    }
                }
            }
        }
    }
}
