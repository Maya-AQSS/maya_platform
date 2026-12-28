<?php

declare(strict_types=1);

namespace Tests\Unit;

use Maya\Editor\Renderers\TiptapHtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TiptapHtmlRenderer tests: validates that the renderer produces safe HTML
 * from Tiptap/ProseMirror JSON documents, with emphasis on XSS prevention,
 * protocol blocking (javascript:, data:, vbscript:), color sanitization,
 * numeric cast for colspan/rowspan, and mark/list/table rendering.
 */
final class TiptapHtmlRendererTest extends TestCase
{
    private static function render(array $doc): string
    {
        return TiptapHtmlRenderer::renderDoc($doc);
    }

    // ─── test_01: empty doc ─────────────────────────────────────────────────

    public function test_01_renders_empty_array_to_empty_string(): void
    {
        $doc = ['type' => 'doc', 'content' => []];
        $this->assertSame('', self::render($doc));
    }

    // ─── test_02: paragraph ─────────────────────────────────────────────────

    public function test_02_renders_paragraph_with_inline_text(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [['type' => 'text', 'text' => 'Hola mundo']],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<p>Hola mundo</p>', $html);
    }

    // ─── test_03: heading levels 1–6 ────────────────────────────────────────

    public function test_03_renders_heading_levels_1_to_6(): void
    {
        $docs = [
            1 => ['type' => 'doc', 'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 1],
                'content' => [['type' => 'text', 'text' => 'T1']],
            ]]],
            2 => ['type' => 'doc', 'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 2],
                'content' => [['type' => 'text', 'text' => 'T2']],
            ]]],
            3 => ['type' => 'doc', 'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 3],
                'content' => [['type' => 'text', 'text' => 'T3']],
            ]]],
            4 => ['type' => 'doc', 'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 4],
                'content' => [['type' => 'text', 'text' => 'T4']],
            ]]],
            5 => ['type' => 'doc', 'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 5],
                'content' => [['type' => 'text', 'text' => 'T5']],
            ]]],
            6 => ['type' => 'doc', 'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 6],
                'content' => [['type' => 'text', 'text' => 'T6']],
            ]]],
        ];

        foreach ($docs as $level => $doc) {
            $html = self::render($doc);
            $this->assertStringContainsString('<h'.$level.'>T'.$level.'</h'.$level.'>', $html);
        }
    }

    // ─── test_04: invalid heading level clamped ────────────────────────────

    public function test_04_clamps_invalid_heading_level(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'heading',
                'attrs' => ['level' => 99],
                'content' => [['type' => 'text', 'text' => 'X']],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<h6>X</h6>', $html);
    }

    // ─── test_05: HTML escaping in text ────────────────────────────────────

    public function test_05_escapes_html_in_user_text(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [['type' => 'text', 'text' => '<script>alert("xss")</script>']],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    // ─── test_06: mark nesting (bold, italic, underline) ────────────────────

    public function test_06_applies_bold_italic_underline_marks(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [[
                    'type' => 'text',
                    'text' => 'foo',
                    'marks' => [
                        ['type' => 'bold'],
                        ['type' => 'italic'],
                        ['type' => 'underline'],
                    ],
                ]],
            ]],
        ];

        $html = self::render($doc);
        // Mark order in TiptapHtmlRenderer: bold → italic → underline.
        $this->assertStringContainsString('<u><em><strong>foo</strong></em></u>', $html);
    }

    public function test_06b_colored_underline_carries_text_decoration_color(): void
    {
        // Subrayado + color de texto: el `<u>` debe fijar `text-decoration-color`
        // con el color del texto, si no la línea sale negra (no hereda del span hijo).
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => ['backgroundColor' => '#ffff00'],
                'content' => [[
                    'type' => 'text',
                    'text' => 'rojo',
                    'marks' => [
                        ['type' => 'underline'],
                        ['type' => 'textStyle', 'attrs' => ['color' => '#ff0000']],
                    ],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<u style="text-decoration-color:#ff0000">', $html);
        $this->assertStringContainsString('background-color:#ffff00', $html);
    }

    public function test_06c_plain_underline_without_color_stays_bare(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [['type' => 'text', 'text' => 'plano', 'marks' => [['type' => 'underline']]]],
            ]],
        ];

        $this->assertStringContainsString('<u>plano</u>', self::render($doc));
    }

    // ─── test_07: bullet list ───────────────────────────────────────────────

    public function test_07_renders_bullet_list_item(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'bulletList',
                'content' => [[
                    'type' => 'listItem',
                    'attrs' => [],
                    'content' => [[
                        'type' => 'paragraph',
                        'content' => [['type' => 'text', 'text' => 'item1']],
                    ]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<ul><li>item1</li></ul>', $html);
    }

    // ─── test_08: link (safe URL) ───────────────────────────────────────────

    public function test_08_renders_link(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [[
                    'type' => 'text',
                    'text' => 'click',
                    'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com']]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<a href="https://example.com">click</a>', $html);
    }

    // ─── test_09: javascript: protocol blocked ──────────────────────────────

    public function test_09_blocks_javascript_protocol_in_link(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [[
                    'type' => 'text',
                    'text' => 'x',
                    'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('href=""', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    // ─── test_10: expression() in color sanitized ───────────────────────────

    public function test_10_sanitizes_color_to_hex_or_named_only(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => ['textColor' => 'expression(alert(1))'],
                'content' => [['type' => 'text', 'text' => 'x']],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringNotContainsString('expression', $html);
        $this->assertStringContainsString('color:inherit', $html);
    }

    // ─── test_11: valid hex color ───────────────────────────────────────────

    public function test_11_accepts_valid_hex_color(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => ['textColor' => '#abcdef'],
                'content' => [['type' => 'text', 'text' => 'x']],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('color:#abcdef', $html);
    }

    // ─── test_12: unknown block type fallback ───────────────────────────────

    public function test_12_unknown_block_type_falls_back_safely(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'weirdCustomBlock',
                'attrs' => [],
                'content' => [['type' => 'text', 'text' => 'fallback']],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('fallback', $html);
    }

    public function test_12b_unknown_block_keeps_its_nested_blocks(): void
    {
        $html = self::render(['type' => 'doc', 'content' => [[
            'type' => 'details',
            'content' => [
                ['type' => 'detailsSummary', 'content' => [['type' => 'text', 'text' => 'título']]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'dentro']]],
            ],
        ]]]);

        $this->assertSame(
            '<div data-node-type="details"><div data-node-type="detailsSummary">título</div><p>dentro</p></div>',
            $html,
        );
    }

    // ─── test_13: table with header and body ────────────────────────────────

    public function test_13_renders_table_with_header_and_body(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'table',
                'content' => [
                    [
                        'type' => 'tableRow',
                        'content' => [
                            [
                                'type' => 'tableHeader',
                                'attrs' => ['colspan' => 1, 'rowspan' => 1],
                                'content' => [[
                                    'type' => 'paragraph',
                                    'content' => [['type' => 'text', 'text' => 'Módulo']],
                                ]],
                            ],
                            [
                                'type' => 'tableHeader',
                                'attrs' => ['colspan' => 1, 'rowspan' => 1],
                                'content' => [[
                                    'type' => 'paragraph',
                                    'content' => [['type' => 'text', 'text' => 'Nota']],
                                ]],
                            ],
                        ],
                    ],
                    [
                        'type' => 'tableRow',
                        'content' => [
                            [
                                'type' => 'tableCell',
                                'attrs' => ['colspan' => 1, 'rowspan' => 1],
                                'content' => [[
                                    'type' => 'paragraph',
                                    'content' => [['type' => 'text', 'text' => 'Programación']],
                                ]],
                            ],
                            [
                                'type' => 'tableCell',
                                'attrs' => ['colspan' => 1, 'rowspan' => 1],
                                'content' => [[
                                    'type' => 'paragraph',
                                    'content' => [['type' => 'text', 'text' => 'Notable']],
                                ]],
                            ],
                        ],
                    ],
                ],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<th>', $html);
        $this->assertStringContainsString('Módulo', $html);
        $this->assertStringContainsString('<td>', $html);
        $this->assertStringContainsString('Programación', $html);
    }

    // ─── test_13b: header row wrapped in <thead> (repeats on page breaks) ────

    public function test_13b_header_row_is_wrapped_in_thead(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'table',
                'content' => [
                    [
                        'type' => 'tableRow',
                        'content' => [[
                            'type' => 'tableHeader',
                            'attrs' => ['colspan' => 1, 'rowspan' => 1],
                            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Cabecera']]]],
                        ]],
                    ],
                    [
                        'type' => 'tableRow',
                        'content' => [[
                            'type' => 'tableCell',
                            'attrs' => ['colspan' => 1, 'rowspan' => 1],
                            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Cuerpo']]]],
                        ]],
                    ],
                ],
            ]],
        ];

        $html = self::render($doc);
        // La cabecera va en <thead> para que WeasyPrint (display: table-header-group)
        // la repita al partir la tabla entre páginas, evitando páginas en blanco.
        $this->assertStringContainsString('<thead><tr><th>', $html);
        $this->assertStringContainsString('<tbody><tr><td>', $html);
        $this->assertStringContainsString('Cabecera', $html);
        $this->assertStringContainsString('Cuerpo', $html);
    }

    // ─── test_14: empty table ───────────────────────────────────────────────

    public function test_14_empty_table_produces_empty_output(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [['type' => 'table', 'content' => []]],
        ];

        $this->assertSame('', self::render($doc));
    }

    // ─── test_15: nested bullet list ───────────────────────────────────────

    public function test_15_nested_bullet_list(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'bulletList',
                'content' => [
                    [
                        'type' => 'listItem',
                        'attrs' => [],
                        'content' => [
                            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'outer']]],
                            [
                                'type' => 'bulletList',
                                'content' => [[
                                    'type' => 'listItem',
                                    'attrs' => [],
                                    'content' => [[
                                        'type' => 'paragraph',
                                        'content' => [['type' => 'text', 'text' => 'inner']],
                                    ]],
                                ]],
                            ],
                        ],
                    ],
                ],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('outer', $html);
        $this->assertStringContainsString('inner', $html);
        $this->assertMatchesRegularExpression('/<ul>.*<ul>.*inner.*<\/ul>.*<\/ul>/s', $html);
    }

    // ─── test_16: checked task list ──────────────────────────────────────────

    public function test_16_checkbox_data_preserved(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'taskList',
                'content' => [[
                    'type' => 'taskItem',
                    'attrs' => ['checked' => true],
                    'content' => [[
                        'type' => 'paragraph',
                        'content' => [['type' => 'text', 'text' => 'done']],
                    ]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('class="checklist"', $html);
        $this->assertStringContainsString('checked', $html);
        $this->assertStringContainsString('done', $html);
    }

    // ─── test_17: XSS in image URL ──────────────────────────────────────────

    public function test_17_dangerous_image_src_is_dropped(): void
    {
        // Quote-injection / non-URL garbage → image is dropped entirely.
        $bad = self::render([
            'type' => 'doc',
            'content' => [[
                'type' => 'image',
                'attrs' => ['src' => '" onerror="alert(1)', 'alt' => '', 'caption' => 'cap'],
            ]],
        ]);
        $this->assertStringNotContainsString('onerror=', $bad);
        $this->assertStringNotContainsString('<img', $bad);

        // javascript: image src is also dropped.
        $js = self::render([
            'type' => 'doc',
            'content' => [['type' => 'image', 'attrs' => ['src' => 'javascript:alert(1)']]],
        ]);
        $this->assertStringNotContainsString('<img', $js);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function embeddedImages(): array
    {
        return [
            'PNG' => ['image/png', 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='],
            'JPEG' => ['image/jpeg', '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='],
            'GIF' => ['image/gif', 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'],
            'WebP' => ['image/webp', 'UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'],
        ];
    }

    #[DataProvider('embeddedImages')]
    public function test_17_embedded_image_is_kept_with_its_real_type(string $type, string $base64): void
    {
        $image = fn (string $src): string => self::render(['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => $src, 'alt' => 'a']]]]);
        $expected = '<img src="data:'.$type.';base64,'.$base64.'" alt="a">';

        $this->assertSame($expected, $image("data:{$type};base64,{$base64}"));
        $this->assertSame($expected, $image("data:image/svg+xml;charset=utf-8;base64,{$base64}"));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function rejectedImages(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
        $link = fn (string $src): string => '<a href="'.$src.'">foto</a>';

        return [
            'SVG' => ['data:image/svg+xml;base64,'.base64_encode($svg), ''],
            'SVG que dice ser PNG' => ['data:image/png;base64,'.base64_encode($svg), ''],
            'SVG sin base64' => ['data:image/svg+xml;utf8,'.$svg, ''],
            'BMP' => ['data:image/bmp;base64,'.base64_encode('BM'.pack('VvvV', 58, 0, 0, 54).pack('VVVvvVVVVVV', 40, 1, 1, 1, 24, 0, 4, 0, 0, 0, 0)."\0\0\0\0"), ''],
            'base64 roto' => ['data:image/png;base64,%%%', ''],
            'fichero' => ['file:///srv/a.png', ''],
            'ruta absoluta' => ['/srv/a.png', ''],
            'ruta relativa' => ['../a.png', ''],
            'sin protocolo' => ['//ejemplo.test/a.png', ''],
            'otra web' => ['https://ejemplo.test/a.png', $link('https://ejemplo.test/a.png')],
            'nuestro nombre dentro de otro' => ['https://api.test.ejemplo.test/media/a.png', $link('https://api.test.ejemplo.test/media/a.png')],
            'nuestro nombre como usuario' => ['https://api.test@ejemplo.test/media/a.png', $link('https://api.test@ejemplo.test/media/a.png')],
            'otra ruta nuestra' => ['https://api.test/privado', $link('https://api.test/privado')],
            'una carpeta que empieza igual' => ['https://api.test/media-privada/a.png', $link('https://api.test/media-privada/a.png')],
            'salirse de la carpeta' => ['https://api.test/media/../privado', $link('https://api.test/media/../privado')],
            'salirse con escapes' => ['https://api.test/media/%2e%2E/privado', $link('https://api.test/media/%2e%2E/privado')],
            'barra invertida' => ['https://api.test/media/\\ejemplo.test/a.png', $link('https://api.test/media/\\ejemplo.test/a.png')],
        ];
    }

    #[DataProvider('rejectedImages')]
    public function test_17_image_from_elsewhere_is_not_loaded(string $src, string $expected): void
    {
        $nodes = [['type' => 'image', 'attrs' => ['src' => $src, 'alt' => 'foto']]];

        $this->assertSame($expected, TiptapHtmlRenderer::renderNodes($nodes, ['https://api.test/media', '', '/']));
    }

    public function test_17_images_of_the_app_are_kept_at_any_depth(): void
    {
        $src = 'https://api.test/media/0198c1d2-aaaa-7bbb-8ccc-0123456789ab?ct=document&ci=5&token=abc123';
        $image = ['type' => 'image', 'attrs' => ['src' => $src, 'alt' => 'foto']];
        $doc = ['type' => 'doc', 'content' => [
            $image,
            ['type' => 'paragraph', 'content' => [$image]],
            ['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [
                ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'blockquote', 'content' => [$image]]]]]],
            ]]]]]],
        ]];
        $img = '<img src="'.htmlspecialchars($src).'" alt="foto">';

        $this->assertSame(3, substr_count(TiptapHtmlRenderer::renderDoc($doc, ['https://api.test/media/']), $img));
        $this->assertStringNotContainsString('<img', TiptapHtmlRenderer::renderDoc($doc));
    }

    // ─── test_18: list item with bold + code ────────────────────────────────

    public function test_18_list_item_with_multiple_marks(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'bulletList',
                'content' => [[
                    'type' => 'listItem',
                    'attrs' => [],
                    'content' => [[
                        'type' => 'paragraph',
                        'content' => [[
                            'type' => 'text',
                            'text' => 'bold',
                            'marks' => [
                                ['type' => 'bold'],
                                ['type' => 'code'],
                            ],
                        ]],
                    ]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<code>', $html);
    }

    // ─── test_19: colspan cast to numeric, onclick blocked ──────────────────

    public function test_19_colspan_and_rowspan_are_numeric_only(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'table',
                'content' => [[
                    'type' => 'tableRow',
                    'content' => [[
                        'type' => 'tableHeader',
                        'attrs' => ['colspan' => 2, 'rowspan' => 1],
                        'content' => [[
                            'type' => 'paragraph',
                            'content' => [['type' => 'text', 'text' => 'h']],
                        ]],
                    ]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertMatchesRegularExpression('/colspan="2"/', $html);
    }

    // ─── test_20: data: protocol blocked ────────────────────────────────────

    public function test_20_data_url_protocol_blocked_in_link(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [[
                    'type' => 'text',
                    'text' => 'x',
                    'marks' => [['type' => 'link', 'attrs' => ['href' => 'data:text/html,<script>alert(1)</script>']]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('href=""', $html);
        $this->assertStringNotContainsString('data:', $html);
    }

    // ─── test_21: vbscript: protocol blocked ────────────────────────────────

    public function test_21_vbscript_protocol_blocked_in_link(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'attrs' => [],
                'content' => [[
                    'type' => 'text',
                    'text' => 'x',
                    'marks' => [['type' => 'link', 'attrs' => ['href' => 'vbscript:msgbox(1)']]],
                ]],
            ]],
        ];

        $html = self::render($doc);
        $this->assertStringContainsString('href=""', $html);
        $this->assertStringNotContainsString('vbscript:', $html);
    }

    // ─── test_22: safe protocols allowed ────────────────────────────────────

    public function test_22_https_and_http_protocols_allowed(): void
    {
        $validUrls = [
            'https://example.com',
            'http://example.com',
            'mailto:user@example.com',
            'tel:+1234567890',
            '#anchor',
            '/relative/path',
            './current/path',
            '../parent/path',
        ];

        foreach ($validUrls as $url) {
            $doc = [
                'type' => 'doc',
                'content' => [[
                    'type' => 'paragraph',
                    'attrs' => [],
                    'content' => [[
                        'type' => 'text',
                        'text' => 'link',
                        'marks' => [['type' => 'link', 'attrs' => ['href' => $url]]],
                    ]],
                ]],
            ];

            $html = self::render($doc);
            $escaped = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->assertStringContainsString('href="'.$escaped.'"', $html, "URL $url should be preserved");
        }
    }

    // ─── test_23: iframe ────────────────────────────────────────────────────

    public function test_23_iframe_only_https_and_isolated(): void
    {
        $iframe = fn (string $src): string => self::render([
            'type' => 'doc',
            'content' => [['type' => 'iframe', 'attrs' => ['src' => $src, 'title' => 'Vídeo']]],
        ]);

        $html = $iframe('https://www.youtube.com/embed/abc');
        $this->assertStringContainsString('src="https://www.youtube.com/embed/abc" title="Vídeo"', $html);
        $this->assertStringContainsString('sandbox="allow-scripts"', $html);

        foreach (['', 'javascript:alert(1)', 'data:text/html,x', 'http://ejemplo.test/', '/ruta', '//ejemplo.test/'] as $src) {
            $this->assertSame('', $iframe($src), "«{$src}» no debe pintar un iframe");
        }
    }

    // ─── test_24: image inside a paragraph ──────────────────────────────────

    public function test_24_image_inside_paragraph_is_kept_in_place(): void
    {
        $html = self::render(['type' => 'doc', 'content' => [[
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'antes '],
                ['type' => 'image', 'attrs' => ['src' => 'https://ejemplo.test/a.png', 'alt' => 'foto']],
                ['type' => 'text', 'text' => ' después'],
            ],
        ]]]);

        $this->assertSame('<p>antes <a href="https://ejemplo.test/a.png">foto</a> después</p>', $html);
    }

    public function test_24_unknown_inline_content_and_invalid_utf8_keep_their_text(): void
    {
        $html = self::render(['type' => 'doc', 'content' => [[
            'type' => 'paragraph',
            'content' => [
                ['type' => 'nota', 'content' => [['type' => 'text', 'text' => 'dentro ']]],
                ['type' => 'text', 'text' => "roto \xB1 fin"],
            ],
        ]]]);

        $this->assertSame("<p>dentro roto \u{FFFD} fin</p>", $html);
    }

    // ─── test_25: ordered list start ────────────────────────────────────────

    public function test_25_ordered_list_keeps_its_start(): void
    {
        $list = fn (array $attrs): string => self::render(['type' => 'doc', 'content' => [[
            'type' => 'orderedList',
            'attrs' => $attrs,
            'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'cinco']]]]]],
        ]]]);

        $this->assertSame('<ol start="5"><li>cinco</li></ol>', $list(['start' => 5]));
        $this->assertSame('<ol><li>cinco</li></ol>', $list(['start' => 1]));
        $this->assertSame('<ol><li>cinco</li></ol>', $list([]));
    }

    // ─── test_26: several paragraphs in a list item ─────────────────────────

    public function test_26_paragraphs_of_a_list_item_stay_apart(): void
    {
        $paragraph = fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];

        $this->assertSame('<ul><li>uno<p>dos</p></li></ul>', self::render(['type' => 'doc', 'content' => [[
            'type' => 'bulletList',
            'content' => [['type' => 'listItem', 'content' => [$paragraph('uno'), $paragraph('dos')]]],
        ]]]));
        $this->assertStringContainsString('> uno<p>dos</p></li>', self::render(['type' => 'doc', 'content' => [[
            'type' => 'taskList',
            'content' => [['type' => 'taskItem', 'content' => [$paragraph('uno'), $paragraph('dos')]]],
        ]]]));
    }

    // ─── test_27: formats the editor offers ─────────────────────────────────

    public function test_27_indent_becomes_margin(): void
    {
        $paragraph = fn (mixed $indent): string => self::render(['type' => 'doc', 'content' => [[
            'type' => 'paragraph',
            'attrs' => ['indent' => $indent],
            'content' => [['type' => 'text', 'text' => 'x']],
        ]]]);

        $this->assertSame('<p style="margin-left:6em">x</p>', $paragraph(3));
        $this->assertSame('<p style="margin-left:16em">x</p>', $paragraph(99));
        foreach ([0, -2, null, 'x;color:red'] as $none) {
            $this->assertSame('<p>x</p>', $paragraph($none));
        }
    }

    public function test_28_rgb_colors_are_kept_only_when_well_formed(): void
    {
        $color = fn (string $value): string => self::render(['type' => 'doc', 'content' => [[
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'textStyle', 'attrs' => ['color' => $value]]]]],
        ]]]);

        $this->assertStringContainsString('color:rgb(255, 0, 12)', $color('rgb(255, 0, 12)'));
        foreach (['rgb(300, 0, 0)', 'rgb(1, 2)', 'rgb(1, 2, 3); background:url(x)', "rgb(1, 2, 3)\n", 'rgb(var(--x), 0, 0)'] as $bad) {
            $this->assertStringContainsString('style="color:inherit"', $color($bad));
        }
    }

    public function test_29_highlight_without_color_uses_the_default(): void
    {
        $highlight = fn (array $mark): string => self::render(['type' => 'doc', 'content' => [[
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'highlight'] + $mark]]],
        ]]]);

        $this->assertSame('<p><span style="background-color:#ffff00">x</span></p>', $highlight([]));
        $this->assertSame('<p><span style="background-color:#ffff00">x</span></p>', $highlight(['attrs' => ['color' => null]]));
        $this->assertSame('<p><span style="background-color:#aabbcc">x</span></p>', $highlight(['attrs' => ['color' => '#aabbcc']]));
    }
}
