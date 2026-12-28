# shared-editor-laravel

Server-side renderers for TipTap/ProseMirror JSON documents.

## Components

- **`Maya\Editor\Renderers\TiptapHtmlRenderer`** — Converts a ProseMirror JSON doc to safe HTML. Used for PDF/UA generation and Blade SSR previews. Domain-agnostic; accepts any ProseMirror document.
- **`Maya\Editor\Renderers\BlockNoteToTiptap`** — Converts legacy BlockNote JSON to ProseMirror JSON. Used during the BlockNote → TipTap migration.
- **`Maya\Editor\Support\DocxExporter`** — HTML to .docx export via `phpoffice/phpword` (optional dependency).

## Usage

```php
use Maya\Editor\Renderers\TiptapHtmlRenderer;

$html = TiptapHtmlRenderer::renderDoc($tiptapJson);
```

Migration from legacy BlockNote:

```php
use Maya\Editor\Renderers\BlockNoteToTiptap;
use Maya\Editor\Renderers\TiptapHtmlRenderer;

$tiptapDoc = BlockNoteToTiptap::convert($blockNoteJson);
$html = TiptapHtmlRenderer::renderDoc($tiptapDoc);
```

## Security

- Strict HTML escaping via `htmlspecialchars` (no `e()` Laravel helper — package is framework-agnostic at render time).
- Color values whitelisted to named colors / hex.
- `colspan`/`rowspan` cast to `int` before rendering.
- Images: only inline ones whose decoded content is PNG, JPEG, GIF or WebP (no SVG), plus URLs under the base URLs you pass: `renderDoc($doc, ['https://api.example.org/media'])`. The HTML may end up in a server-side converter that downloads them, so pass only your own. Any other `http(s):` image becomes a link; the rest are dropped. Iframes: only `https:`, with `sandbox="allow-scripts"`. Callers should still add a CSP for defence in depth.
- `DocxExporter` never fetches images: only inline PNG, JPEG and GIF ones are embedded; the rest become a link or their `alt` text.
