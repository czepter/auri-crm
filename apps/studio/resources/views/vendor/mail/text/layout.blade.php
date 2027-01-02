@php
$toPlain = static function (string $input): string {
    $text = str_replace(["\r\n", "\r"], "\n", $input);

    $text = preg_replace_callback(
        '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')[^>]*>(.*?)<\/a>/is',
        static function (array $m): string {
            $url = trim(html_entity_decode($m[1] !== '' ? $m[1] : $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $label = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($url === '') {
                return $label;
            }

            if ($label === '' || $label === $url) {
                return $url;
            }

            if (strcasecmp($url, 'mailto:'.$label) === 0) {
                return $label;
            }

            return "{$label} ({$url})";
        },
        $text,
    ) ?? $text;

    $text = preg_replace(
        ['/<br\s*\/?>\n?/i', '/<\/p>/i', '/<hr\s*\/?>/i', '/<\/(?:div|tr|li|h[1-6]|blockquote)>/i'],
        ["\n", "\n\n", "\n\n", "\n"],
        $text,
    ) ?? $text;

    $text = strip_tags($text);

    $text = preg_replace('/^[ \t]*#{1,6}[ \t]+/m', '', $text) ?? $text;
    $text = preg_replace('/\*\*([^\n]+?)\*\*/', '$1', $text) ?? $text;
    $text = preg_replace_callback(
        '/\[([^\]]+)\]\((https?:\/\/[^)\s]+|mailto:[^)\s]+|\/[^)\s]+)\)/i',
        static fn (array $m): string => trim($m[1]) === trim($m[2]) ? trim($m[2]) : trim($m[1]).': '.trim($m[2]),
        $text,
    ) ?? $text;

    $text = preg_replace('/^[ \t]+|[ \t]+$/m', '', $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

    // Decoded last, so a typed "#" written as an entity is not taken for a heading.
    return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
};
@endphp
@if($showBrand ?? true)
{{ $brand ?? config('app.name') }}

@endif
{!! $toPlain((string) $slot) !!}
@isset($subcopy)

{!! $toPlain((string) $subcopy) !!}
@endisset
@if(! empty($mailFooter))

{!! $toPlain((string) $mailFooter) !!}
@endif
