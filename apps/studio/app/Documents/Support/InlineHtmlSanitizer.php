<?php

namespace App\Documents\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Server-side HTML allow-list for inline editor markup, quote/invoice letter
 * prose, and full document/template/contract HTML.
 *
 * Parses through PHP's native WHATWG HTML5 parser (\Dom\HTMLDocument) so
 * nested, malformed, entity-encoded and foreign-namespace (SVG/MathML) markup
 * cannot slip past the allow-list.
 */
class InlineHtmlSanitizer
{
    private const HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    /** tag => allowed attributes. Mirrors DOCUMENT_INLINE in sanitizeInline.ts. */
    private const ALLOW = [
        'b' => [],
        'strong' => [],
        'i' => [],
        'em' => [],
        'u' => [],
        'br' => [],
        'a' => ['href'],
        'span' => ['class', 'data-mf'],
    ];

    /**
     * #480: the letter text around a quote's or an invoice's positions — the
     * text blocks DocumentBlockCatalog::letter() offers, and nothing a
     * layout would have to make room for.
     */
    private const LETTER = [
        'p' => [],
        'h1' => [],
        'h2' => [],
        'h3' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'blockquote' => [],
        'cite' => [],
        'hr' => ['class'],
    ];

    /** Full document/template/contract/letterhead markup emitted by the block editor and legacy templates. */
    private const DOCUMENT = [
        'b' => ['class', 'style'],
        'strong' => ['class', 'style'],
        'i' => ['class', 'style'],
        'em' => ['class', 'style'],
        'u' => ['class', 'style'],
        's' => ['class', 'style'],
        'mark' => ['class', 'style'],
        'del' => ['class', 'style'],
        'ins' => ['class', 'style'],
        'code' => ['class', 'style'],
        'pre' => ['class', 'style'],
        'small' => ['class', 'style'],
        'sub' => ['class', 'style'],
        'sup' => ['class', 'style'],
        'br' => [],
        'a' => ['href', 'class', 'style'],
        'span' => ['class', 'data-mf', 'style'],
        'p' => ['class', 'style'],
        'div' => ['class', 'style'],
        'section' => ['class', 'style'],
        'header' => ['class', 'style'],
        'footer' => ['class', 'style'],
        'address' => ['class', 'style'],
        'h1' => ['class', 'style'],
        'h2' => ['class', 'style'],
        'h3' => ['class', 'style'],
        'h4' => ['class', 'style'],
        'h5' => ['class', 'style'],
        'h6' => ['class', 'style'],
        'ul' => ['class', 'style'],
        'ol' => ['class', 'style'],
        'li' => ['class', 'style'],
        'dl' => ['class', 'style'],
        'dt' => ['class', 'style'],
        'dd' => ['class', 'style'],
        'blockquote' => ['class', 'style'],
        'cite' => ['class', 'style'],
        'figure' => ['class', 'style'],
        'figcaption' => ['class', 'style'],
        'img' => ['src', 'alt', 'title', 'width', 'height', 'align', 'class', 'style'],
        'hr' => ['class', 'style'],
        'table' => ['class', 'style', 'width', 'cellpadding', 'cellspacing'],
        'caption' => ['class', 'style'],
        'colgroup' => ['class', 'style', 'span'],
        'col' => ['class', 'style', 'span', 'width'],
        'thead' => ['class', 'style'],
        'tbody' => ['class', 'style'],
        'tfoot' => ['class', 'style'],
        'tr' => ['class', 'style'],
        'th' => ['class', 'style', 'width', 'valign', 'align', 'colspan', 'rowspan'],
        'td' => ['class', 'style', 'width', 'valign', 'align', 'colspan', 'rowspan'],
    ];

    private const SAFE_HREF = '/^(?:https?:\/\/|mailto:)/i';

    private const SAFE_DATA_IMAGE = '/^data:(image\/(?:png|jpe?g|gif|webp));base64,([A-Za-z0-9+\/\s]+=*)$/i';

    private const MERGE_HREF = '/^\{\{\s*[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*\s*\}\}$/';

    private const ALLOWED_CSS_PROPERTIES = [
        'height', 'min-height', 'max-height',
        'width', 'min-width', 'max-width',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-color', 'border-width', 'border-style', 'border-radius',
        'border-collapse', 'border-spacing', 'table-layout',
        'background', 'background-color',
        'color', 'text-align', 'text-indent', 'vertical-align', 'text-decoration', 'text-transform', 'white-space', 'word-break',
        'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing',
        'list-style-type',
        'break-after', 'break-before', 'break-inside',
        'page-break-after', 'page-break-before', 'page-break-inside',
        'display', 'gap', 'justify-content', 'align-items', 'flex',
        'float', 'clear', 'object-fit',
    ];

    // No colons, slashes, backslashes, quotes, `@`, or functions other than numeric rgb()/rgba().
    private const SAFE_CSS_VALUE = '/^(?:rgba?\(\s*\d{1,3}(?:\s*,\s*\d{1,3}){2}(?:\s*,\s*(?:0(?:\.\d+)?|1(?:\.0+)?|\.\d+))?\s*\)|[a-zA-Z0-9#%.,+\-\s])+$/';

    /**
     * Dropped whole, subtree included, so machine source (JS, CSS), HTML5
     * RAWTEXT containers, embedded frames, forms, head directives, and
     * resource-loading media tags never survive or leak their text into a
     * document body.
     */
    private const DROP_WHOLE = [
        'script', 'style', 'noscript', 'noembed', 'noframes', 'template', 'title', 'head',
        'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'param', 'portal',
        'form', 'input', 'button', 'select', 'textarea', 'option', 'optgroup', 'fieldset', 'datalist', 'output',
        'meta', 'link', 'base',
        'img', 'picture', 'source', 'video', 'audio', 'track', 'canvas', 'map', 'area', 'svg', 'math',
        'xmp', 'plaintext',
    ];

    public static function inline(string $html): string
    {
        return self::sanitize($html, self::ALLOW);
    }

    /** Block-level letter HTML: shown in the portal as markup, so held to the same list. */
    public static function letter(?string $html): ?string
    {
        return $html === null ? null : self::sanitize($html, self::ALLOW + self::LETTER);
    }

    /**
     * Sanitizes `intro` and `outro` inside an invoice or credit-note draft payload.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    public static function letterPayload(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        foreach (['intro', 'outro'] as $key) {
            if (is_string($payload[$key] ?? null)) {
                $payload[$key] = self::letter($payload[$key]);
            }
        }

        return $payload;
    }

    /**
     * Full document HTML: contracts, document templates, legal texts, letterhead and footer.
     *
     * Pass $keepMergeHref = true only before MergeFieldResolver runs (storage, editor data,
     * pre-merge cleaning); rendered output must pass false so resolved URLs are verified.
     */
    public static function document(?string $html, bool $keepMergeHref = false): ?string
    {
        return $html === null ? null : self::sanitize($html, self::DOCUMENT, $keepMergeHref);
    }

    /**
     * Every string leaf in a blocks payload, sanitised. A rawHtml block is
     * held to the document allow-list, and image block URLs are checked
     * against the image src allow-list.
     *
     * @param  array<mixed>  $blocks
     * @return array<mixed>
     */
    public static function blocks(array $blocks): array
    {
        return self::walk($blocks, null);
    }

    /** @param  array<string, list<string>>  $allow */
    private static function sanitize(string $html, array $allow, bool $keepMergeHref = false): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $document = HTMLDocument::createFromString(
            '<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
        );

        $body = $document->body;

        if ($body === null) {
            return '';
        }

        self::clean($body, $allow, $keepMergeHref);

        $out = '';

        foreach ($body->childNodes as $child) {
            $out .= $document->saveHtml($child);
        }

        // Dom\HTMLDocument serializes U+00A0 (e.g. Number::currency()) as &nbsp;.
        return str_replace('&nbsp;', "\u{00A0}", $out);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function walk(array $value, ?string $blockType): array
    {
        $clean = [];

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $nestedType = is_string($item['type'] ?? null) ? $item['type'] : $blockType;
                $clean[$key] = self::walk($item, $nestedType);

                continue;
            }

            if (! is_string($item)) {
                $clean[$key] = $item;

                continue;
            }

            $clean[$key] = match (true) {
                $blockType === 'image' && $key === 'url' => self::cleanImageSrc($item) ?? '',
                $blockType === 'rawHtml' => self::document($item, keepMergeHref: true) ?? '',
                default => self::inline($item),
            };
        }

        return $clean;
    }

    /** @param  array<string, list<string>>  $allow */
    private static function clean(Node $node, array $allow, bool $keepMergeHref): void
    {
        // Snapshot first: the loop mutates the live child list.
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof Text) {
                continue;
            }

            if (! $child instanceof Element) {
                $child->parentNode?->removeChild($child);

                continue;
            }

            $tag = strtolower($child->localName);

            if ($child->namespaceURI !== self::HTML_NAMESPACE || (! array_key_exists($tag, $allow) && in_array($tag, self::DROP_WHOLE, true))) {
                $child->parentNode?->removeChild($child);

                continue;
            }

            self::clean($child, $allow, $keepMergeHref);

            if (! array_key_exists($tag, $allow)) {
                self::unwrap($child);

                continue;
            }

            foreach (iterator_to_array($child->attributes) as $attribute) {
                $name = strtolower($attribute->name);

                if (! in_array($name, $allow[$tag], true)) {
                    $child->removeAttributeNode($attribute);

                    continue;
                }

                $cleaned = self::cleanAttribute($name, $attribute->value, $keepMergeHref);

                if ($cleaned === null) {
                    $child->removeAttributeNode($attribute);
                } elseif ($cleaned !== $attribute->value) {
                    $child->setAttribute($name, $cleaned);
                }
            }

            if ($tag === 'img' && ! $child->hasAttribute('src')) {
                $child->parentNode?->removeChild($child);
            }
        }
    }

    private static function cleanAttribute(string $name, string $value, bool $keepMergeHref): ?string
    {
        return match ($name) {
            'href' => self::cleanHref($value, $keepMergeHref),
            'src' => self::cleanImageSrc($value),
            'alt', 'title' => $value,
            'style' => self::cleanStyle($value),
            'class' => self::cleanClass($value),
            'data-mf' => preg_match('/^[a-zA-Z0-9_.]+$/', $value) === 1 ? $value : null,
            'width', 'height' => preg_match('/^\d{1,4}(?:%|px|pt)?$/', trim($value)) === 1 ? trim($value) : null,
            'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'span' => preg_match('/^\d{1,3}$/', trim($value)) === 1 ? trim($value) : null,
            'valign' => in_array(strtolower(trim($value)), ['top', 'middle', 'bottom', 'baseline'], true) ? strtolower(trim($value)) : null,
            'align' => in_array(strtolower(trim($value)), ['left', 'center', 'right', 'justify', 'top', 'middle', 'bottom'], true) ? strtolower(trim($value)) : null,
            default => null,
        };
    }

    private static function cleanImageSrc(string $value): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match(self::SAFE_DATA_IMAGE, $trimmed, $matches) === 1) {
            $payload = preg_replace('/\s+/', '', $matches[2]) ?? '';

            if ($payload === '' || base64_decode($payload, true) === false) {
                return null;
            }

            return 'data:'.strtolower($matches[1]).';base64,'.$payload;
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            return null;
        }

        return self::isPublicHttpUrl($trimmed) ? $trimmed : null;
    }

    private static function isPublicHttpUrl(string $url): bool
    {
        if (preg_match('/^https?:\/\//i', $url) !== 1 || str_contains($url, '\\')) {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = mb_strtolower(rtrim((string) ($parts['host'] ?? ''), '.'), 'UTF-8');

        if ($host === '') {
            return false;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ipv6 = substr($host, 1, -1);

            return filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                && self::isPublicIp($ipv6);
        }

        if (preg_match('/^[a-z0-9._\-äöüß]+$/iu', $host) !== 1) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host);
        }

        if (preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+))*$/i', $host) === 1) {
            return false;
        }

        if (
            ! str_contains($host, '.')
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        return true;
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = @inet_pton($ip);

        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
            $mapped = inet_ntop(substr($packed, 12));

            return $mapped !== false
                && filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }

    private static function cleanHref(string $value, bool $keepMergeHref): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '' || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            return null;
        }

        if ($keepMergeHref && preg_match(self::MERGE_HREF, $trimmed) === 1) {
            return $trimmed;
        }

        return preg_match(self::SAFE_HREF, $trimmed) === 1 ? $trimmed : null;
    }

    private static function cleanStyle(string $value): ?string
    {
        $kept = [];

        foreach (explode(';', $value) as $declaration) {
            $parts = explode(':', $declaration, 2);

            if (count($parts) !== 2) {
                continue;
            }

            $property = strtolower(trim($parts[0]));
            $propValue = trim($parts[1]);

            if ($propValue === '' || ! in_array($property, self::ALLOWED_CSS_PROPERTIES, true)) {
                continue;
            }

            if (preg_match(self::SAFE_CSS_VALUE, $propValue) !== 1) {
                continue;
            }

            $kept[] = "{$property}:{$propValue}";
        }

        return $kept === [] ? null : implode(';', $kept);
    }

    private static function cleanClass(string $value): ?string
    {
        $tokens = array_values(array_filter(
            preg_split('/\s+/', trim($value)) ?: [],
            static fn (string $token): bool => preg_match('/^[a-zA-Z0-9_-]+$/', $token) === 1,
        ));

        return $tokens === [] ? null : implode(' ', $tokens);
    }

    /** Keeps the author's text, drops the tag around it. */
    private static function unwrap(Element $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }
}
