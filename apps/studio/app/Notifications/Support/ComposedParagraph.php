<?php

namespace App\Notifications\Support;

use Illuminate\Support\HtmlString;

final class ComposedParagraph
{
    /** What Markdown reads as a block at the start of a line. */
    private const BLOCK_MARKER = '/^(?:#+|-+|=+|\*+|\++|_+|~+|\|+|:+|\\\\+|\[(?=[^\]]*\]:)|\d{1,9}\K[.)])/';

    /**
     * A paragraph that arrives as typed. Markers become numeric entities, which Markdown
     * takes for text, and two spaces keep the lines apart that MailMessage::line() would join.
     */
    public static function line(string $paragraph): string|HtmlString
    {
        $lines = array_map(trim(...), preg_split('/\R/', trim($paragraph)));
        $literal = implode("  \n", array_map(self::literal(...), $lines));

        return count($lines) === 1 && $literal === e($lines[0]) ? $lines[0] : new HtmlString($literal);
    }

    private static function literal(string $line): string
    {
        $marked = preg_replace_callback(
            self::BLOCK_MARKER,
            fn (array $found) => implode('', array_map(fn (string $char) => '&#'.ord($char).';', str_split($found[0]))),
            e($line),
        );

        return str_replace('`', '&#96;', $marked);
    }
}
