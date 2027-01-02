<?php

namespace App\Notifications\Support;

use Illuminate\Support\HtmlString;

final class ComposedParagraph
{
    /** MailMessage::line() joins the lines of a plain string; two spaces keep them apart in HTML and text alike. */
    public static function line(string $paragraph): string|HtmlString
    {
        $lines = array_map(trim(...), preg_split('/\R/', trim($paragraph)));

        return count($lines) === 1 ? $lines[0] : new HtmlString(implode("  \n", array_map(e(...), $lines)));
    }
}
