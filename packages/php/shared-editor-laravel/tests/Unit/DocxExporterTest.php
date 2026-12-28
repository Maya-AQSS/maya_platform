<?php

declare(strict_types=1);

use Maya\Editor\Renderers\TiptapHtmlRenderer;
use Maya\Editor\Support\DocxExporter;
use PhpOffice\PhpWord\Settings;

const DOCX_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

/** @return array<string, string> contenido de cada fichero del .docx */
function docxFiles(string $html): array
{
    $path = tempnam(sys_get_temp_dir(), 'docx-test-');
    file_put_contents($path, DocxExporter::export($html));
    $zip = new ZipArchive;
    $zip->open($path);
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $files;
}

function documentXml(string $html): string
{
    return docxFiles($html)['word/document.xml'];
}

/** @return list<string> */
function docxImages(string $html): array
{
    return array_values(array_filter(
        docxFiles($html),
        fn (string $name): bool => str_starts_with($name, 'word/media/'),
        ARRAY_FILTER_USE_KEY,
    ));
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

it('exporta el documento entero aunque lleve elementos sin cerrar', function (array $block): void {
    // Como Laravel, que convierte los avisos de PHP en excepciones.
    set_error_handler(fn (int $level, string $message) => throw new ErrorException($message), E_WARNING);

    try {
        expect(docxTextOf(docxParagraph('principio'), $block, docxParagraph('final')))
            ->toStartWith('principio')->toEndWith('final');
    } finally {
        restore_error_handler();
    }
})->with([
    'salto de línea' => [docxParagraph('uno', ['type' => 'hardBreak'], 'dos')],
    'regla' => [['type' => 'horizontalRule']],
    'imagen' => [['type' => 'image', 'attrs' => ['src' => 'https://ejemplo.test/a.png']]],
    'imagen incrustada' => [['type' => 'image', 'attrs' => ['src' => DOCX_PNG]]],
    'tarea' => [['type' => 'taskList', 'content' => [
        ['type' => 'taskItem', 'attrs' => ['checked' => true], 'content' => [docxParagraph('hecha')]],
    ]]],
    'carácter de control' => [docxParagraph("pegado de\u{000B}Word")],
]);

it('marca las tareas hechas y deja sin marcar las pendientes', function (): void {
    $task = fn (bool $checked): string => documentXml(TiptapHtmlRenderer::renderNodes([
        ['type' => 'taskList', 'content' => [
            ['type' => 'taskItem', 'attrs' => ['checked' => $checked], 'content' => [docxParagraph('tarea')]],
        ]],
    ]));

    expect($task(true))->toContain('<w:checked w:val="1"/>')
        ->and($task(false))->toContain('<w:checked w:val="0"/>');
});

it('conserva las líneas de un bloque de código', function (): void {
    $xml = documentXml(TiptapHtmlRenderer::renderNodes([
        ['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => "uno\n  dos"]]],
    ]));

    expect($xml)->toMatch('#uno</w:t>.*<w:br/>.*<w:t xml:space="preserve">  dos</w:t>#s');
});

it('separa los bloques de un mismo punto de lista', function (): void {
    expect(documentXml('<ul><li><p>uno</p><p>dos</p></li></ul>'))->toMatch('#uno</w:t>.*<w:br/>.*dos</w:t>#s');
});

it('numera las listas desde su inicio', function (): void {
    $list = ['type' => 'orderedList', 'attrs' => ['start' => 5], 'content' => [
        ['type' => 'listItem', 'content' => [docxParagraph('cinco')]],
    ]];

    expect(docxFiles(TiptapHtmlRenderer::renderNodes([$list]))['word/numbering.xml'])->toContain('<w:start w:val="5"/>');
});

it('incrusta las imágenes data: y no deja ficheros temporales', function (): void {
    $before = glob(sys_get_temp_dir().'/maya-docx-*');

    expect(docxImages('<p>x</p><img src="'.DOCX_PNG.'">'))->toBe([base64_decode(explode(',', DOCX_PNG)[1])])
        ->and(glob(sys_get_temp_dir().'/maya-docx-*'))->toBe($before);
});

it('no carga imágenes de fuera del documento', function (string $src, string $expected): void {
    $file = sys_get_temp_dir().'/docx-imagen-local.png';
    file_put_contents($file, base64_decode(explode(',', DOCX_PNG)[1]));

    try {
        // `<img/>` cerrado: el HTML propio que ya era XML válido llegaba al lector de PhpWord.
        $files = docxFiles('<p>antes</p><img src="'.str_replace('{fichero}', $file, $src).'" alt="foto"/>');
    } finally {
        unlink($file);
    }

    expect(array_filter(array_keys($files), fn (string $name): bool => str_starts_with($name, 'word/media/')))->toBe([])
        ->and($files['word/document.xml'])->toContain('foto')
        ->and($files['word/_rels/document.xml.rels'])->toContain($expected);
})->with([
    'ruta local' => ['{fichero}', 'styles.xml'],
    'file://' => ['file://{fichero}', 'styles.xml'],
    'data: que no es una imagen' => ['data:image/png;base64,aG9sYQ==', 'styles.xml'],
    'SVG incrustado' => ['data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciLz4=', 'styles.xml'],
    'SVG que dice ser PNG' => ['data:image/png;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciLz4=', 'styles.xml'],
    'WebP, que PhpWord no lee' => ['data:image/webp;base64,UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA', 'styles.xml'],
    'URL, que queda como enlace' => ['https://ejemplo.test/a.png?x=1&amp;y=2', 'Target="https://ejemplo.test/a.png?x=1&amp;y=2"'],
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

function docxTable(string $text): array
{
    return ['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [
        ['type' => 'tableCell', 'content' => [docxParagraph($text)]],
    ]]]];
}

function docxItem(array ...$content): array
{
    return ['type' => 'listItem', 'content' => $content];
}

it('saca las tablas de las listas sin perder el orden', function (array $block, string $expected): void {
    expect(docxTextOf($block, docxParagraph('.fin')))->toBe($expected);
})->with([
    'punto sin lista' => [docxItem(docxParagraph('punto'), docxTable('.tabla')), 'punto.tabla.fin'],
    'varias tablas por lista' => [
        ['type' => 'bulletList', 'content' => [
            docxItem(docxParagraph('uno'), docxTable('.t1'), docxTable('.t2')),
            docxItem(docxParagraph('.dos'), docxTable('.t3')),
        ]],
        'uno.dos.t1.t2.t3.fin',
    ],
    'lista dentro de otra' => [
        ['type' => 'bulletList', 'content' => [
            docxItem(docxParagraph('uno'), docxTable('.t1'), ['type' => 'orderedList', 'content' => [
                docxItem(docxParagraph('.dentro'), docxTable('.t2')),
            ]]),
            docxItem(docxParagraph('.dos')),
        ]],
        'uno.dentro.dos.t1.t2.fin',
    ],
    'tabla con una lista con otra tabla' => [
        ['type' => 'bulletList', 'content' => [docxItem(docxParagraph('uno'), ['type' => 'table', 'content' => [
            ['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [
                ['type' => 'bulletList', 'content' => [docxItem(docxParagraph('.celda'), docxTable('.t2'))]],
                docxParagraph('.tras la lista'),
            ]]]],
        ]])]],
        'uno.celda.t2.tras la lista.fin',
    ],
]);

it('exporta las tablas dentro de otros bloques, también ajustando el texto', function (array $block): void {
    $xml = documentXml(TiptapHtmlRenderer::renderNodes([$block]));

    expect($xml)->toContain('<w:tbl>')->toContain('celda')->not->toContain('w:noWrap');
})->with(function (): array {
    $table = ['type' => 'table', 'content' => [
        ['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [docxParagraph('celda')]]]],
    ]];
    $cellWith = fn (array $node): array => ['type' => 'table', 'content' => [
        ['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [$node]]]],
    ]];
    $quote = ['type' => 'blockquote', 'content' => [docxParagraph('celda')]];

    return [
        'cita' => [['type' => 'blockquote', 'content' => [$table]]],
        'aviso' => [['type' => 'alert', 'content' => [$table]]],
        'punto de lista' => [['type' => 'bulletList', 'content' => [
            ['type' => 'listItem', 'content' => [docxParagraph('punto'), $table]],
        ]]],
        'otra tabla' => [$cellWith($table)],
        'cita dentro de una celda' => [$cellWith($quote)],
    ];
});

it('restaura el ajuste global de escape de PhpWord', function (): void {
    Settings::setOutputEscapingEnabled(false);

    DocxExporter::export('<p>texto</p>');

    expect(Settings::isOutputEscapingEnabled())->toBeFalse();
});
