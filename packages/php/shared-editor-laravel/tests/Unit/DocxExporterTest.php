<?php

declare(strict_types=1);

use Maya\Editor\Renderers\TiptapHtmlRenderer;
use Maya\Editor\Support\DocxExporter;
use PhpOffice\PhpWord\Settings;

function documentXml(string $html): string
{
    $path = tempnam(sys_get_temp_dir(), 'docx-test-');
    file_put_contents($path, DocxExporter::export($html));
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($path);

    return $xml;
}

/** Texto del .docx que sale de pintar los bloques con el renderer y exportarlos. */
function docxTextOf(array ...$blocks): string
{
    $document = new DOMDocument;
    expect($document->loadXML(documentXml(TiptapHtmlRenderer::renderNodes($blocks))))->toBeTrue();

    return $document->textContent;
}

function docxParagraph(string|array ...$inline): array
{
    return ['type' => 'paragraph', 'content' => array_map(
        fn (string|array $node): array => is_string($node) ? ['type' => 'text', 'text' => $node] : $node,
        $inline,
    )];
}

it('conserva los caracteres del texto que pinta el renderer', function (string $text): void {
    expect(docxTextOf(docxParagraph($text)))->toBe($text);
})->with([
    "l'alumne d'FP",
    'Lengua & Literatura',
    'a < b > c',
    'dijo "hola"',
    'col·legi, perquè, això, cigüeña — 25 €',
    'la entidad &apos; escrita tal cual',
]);

it('escapa los caracteres especiales del texto', function (): void {
    $xml = documentXml('<p>Lengua &amp; Literatura: a &lt; b</p>');

    $document = new DOMDocument;
    expect($document->loadXML($xml))->toBeTrue()
        ->and($document->textContent)->toContain('Lengua & Literatura: a < b');
});

it('deja que el texto de las celdas salte de línea, también en tablas anidadas', function (): void {
    $xml = documentXml('<table><tr><td>uno<table><tr><td>dos</td></tr></table></td><td>tres</td></tr></table>');

    expect($xml)->toContain('<w:tbl>')->not->toContain('w:noWrap');
});

it('restaura el ajuste global de escape de PhpWord', function (): void {
    Settings::setOutputEscapingEnabled(false);

    DocxExporter::export('<p>texto</p>');

    expect(Settings::isOutputEscapingEnabled())->toBeFalse();
});
