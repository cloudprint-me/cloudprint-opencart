<?php
declare(strict_types=1);

namespace CloudPrint;

use ArPHP\I18N\Arabic;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Dompdf\Dompdf;
use Dompdf\Options;

final class Pdf
{
    private const TAGS = [
        'h1', 'h2', 'h3', 'p', 'div', 'span', 'strong', 'b', 'em', 'small', 'table', 'thead',
        'tbody', 'th', 'td', 'tr', 'br', 'address', 'ul', 'li',
    ];
    private const CSS = '@page{margin:14mm}
        body{font-family:"DejaVu Sans","Droid Sans Fallback","Nanum Gothic";font-size:10pt;color:#202b35}
        h1{font-size:20pt;color:#185575}
        table{width:100%;border-collapse:collapse;margin-bottom:12pt}
        th,td{border-bottom:0.6pt solid #bacbd4;padding:5pt;vertical-align:top}
        thead td,th{background:#edf5f9;font-weight:bold}';

    private ?Arabic $arabic = null;

    public function sample(string $language, string $label): string
    {
        $path = DIR_CACHE . 'cpoc-sample-' . hash('sha256', $language . $label) . '.pdf';
        $file = fopen($path, 'c+b');
        if (!$file) {
            throw new Failure('invalidPdf');
        }

        try {
            // Concurrent submissions of one operation must use byte-identical PDFs.
            if (!flock($file, LOCK_EX)) {
                throw new Failure('invalidPdf');
            }
            $bytes = stream_get_contents($file);
            if ($bytes && str_ends_with(trim($bytes), '%%EOF')) {
                return $bytes;
            }
            $html = '<body><h1>' . htmlspecialchars($label) . '</h1><p>OpenCart · A4</p></body>';
            $bytes = $this->render($html, $language);
            if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $bytes) !== strlen($bytes)) {
                throw new Failure('invalidPdf');
            }
            return $bytes;
        } finally {
            fclose($file);
        }
    }

    public function render(string $html, string $locale): string
    {
        require_once __DIR__ . '/vendor/autoload.php';

        $dom = new DOMDocument();
        $dom->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $dom->getElementsByTagName('body')->item(0);
        $rtl = preg_match('/^ar(?:[-_]|$)/i', $locale) === 1;
        $content = $body ? $this->sanitize($body, $rtl) : '';
        if (trim(strip_tags($content, '<img>')) === '') {
            throw new Failure('invalidPdf');
        }

        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontDir(__DIR__ . '/fonts');
        $options->setFontCache(DIR_CACHE);
        $options->setTempDir(DIR_CACHE);
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        // Only the inline images produced by image() may reach the renderer.
        $options->setAllowedProtocols(['data://']);

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $css = self::CSS . ($rtl ? 'body,th,td{text-align:right}' : '');
        $pdf->loadHtml('<!doctype html><html><head><meta charset="utf-8"><style>' . $css
            . '</style></head><body>' . $content . '</body></html>', 'UTF-8');
        $pdf->render();
        return $pdf->output();
    }

    private function shapeArabic(string $text, bool $rtl): string
    {
        if (!preg_match('/\p{Arabic}/u', $text)) {
            return $text;
        }

        $encoding = mb_internal_encoding();
        try {
            $this->arabic ??= new Arabic();
            // Ar-PHP moves boundary spaces to the outside of mixed RTL/LTR runs.
            // Pad both ends so the brand, SKU or address stays separate after reordering.
            $mixed = $rtl && preg_match('/\p{Latin}/u', $text);
            $line = $mixed ? ' ' . $text . ' ' : $text;
            $shaped = $this->arabic->utf8Glyphs($line, strlen($line), false, $rtl);
            return $mixed ? trim($shaped) : $shaped;
        } finally {
            mb_internal_encoding($encoding);
        }
    }

    private function sanitize(DOMNode $node, bool $rtl): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars($this->shapeArabic($node->nodeValue, $rtl), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (!$node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, ['style', 'script', 'iframe', 'object', 'link', 'svg', 'form'], true)) {
            return '';
        }
        if ($tag === 'img') {
            return $this->image($node->getAttribute('src'));
        }
        if ($tag === 'br') {
            return '<br>';
        }

        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= $this->sanitize($child, $rtl);
        }
        if (!in_array($tag, self::TAGS, true)) {
            return $inner;
        }
        return '<' . $tag . $this->attributes($node) . '>' . $inner . '</' . $tag . '>';
    }

    private function attributes(DOMElement $node): string
    {
        $attrs = '';
        foreach (['colspan', 'rowspan'] as $name) {
            if ($node->hasAttribute($name)) {
                $attrs .= ' ' . $name . '="' . max(1, min(100, (int) $node->getAttribute($name))) . '"';
            }
        }

        $styles = [];
        foreach (explode(';', $node->getAttribute('style')) as $rule) {
            if (preg_match(
                '/^\s*(color|background-color|font-weight|font-style|text-align|font-size|width|page-break-before|'
                . 'page-break-inside)\s*:\s*(#[0-9a-f]{3,8}|[a-z]+|[0-9.]+(?:pt|px|mm|%)?)\s*$/iD',
                $rule,
                $match
            )) {
                $styles[] = $match[1] . ':' . $match[2];
            }
        }
        if ($styles) {
            $attrs .= ' style="' . implode(';', $styles) . '"';
        }
        if (preg_match('/\btext-(right|end)\b/', $node->getAttribute('class'))) {
            $attrs .= ' align="right"';
        }
        return $attrs;
    }

    private function image(string $src): string
    {
        foreach (['HTTP_CATALOG', 'HTTPS_CATALOG'] as $base) {
            if (defined($base) && str_starts_with($src, constant($base))) {
                $src = substr($src, strlen(constant($base)));
                break;
            }
        }
        $url = parse_url($src);
        if (!$url || isset($url['host']) || isset($url['scheme'])) {
            return '';
        }
        $path = $url['path'] ?? '';
        $root = realpath(DIR_IMAGE . 'catalog');
        if (!$root || !preg_match('~^/?image/catalog/(.+)$~D', $path, $match)) {
            return '';
        }

        $file = realpath($root . '/' . $match[1]);
        if (!$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)
            || !is_file($file) || !is_readable($file) || filesize($file) > 1048576
        ) {
            return '';
        }

        $size = @getimagesize($file);
        if (!$size || $size[0] * $size[1] > 8000000 || !in_array($size['mime'], ['image/png', 'image/jpeg'], true)) {
            return '';
        }
        return '<img width="80" src="data:' . $size['mime'] . ';base64,' . base64_encode(file_get_contents($file)) . '">';
    }
}
