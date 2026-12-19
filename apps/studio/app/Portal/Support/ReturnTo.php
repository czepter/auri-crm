<?php

namespace App\Portal\Support;

/**
 * Where a client wanted to go before the sign-in got in the way (AURIC-122).
 *
 * The value travels in a query string and inside the magic link, so anyone
 * can write it. Only a path on this same surface survives: no scheme, no
 * host, no protocol-relative "//" and no backslash, which browsers read as a
 * slash. The sign-in routes themselves are refused so a link cannot loop.
 */
final class ReturnTo
{
    public const PARAM = 'ziel';

    public static function sanitize(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 2048) {
            return null;
        }

        if (! preg_match('#^/(?!/)[^\\\\\x00-\x1F\x7F]*$#', $value)) {
            return null;
        }

        $parts = parse_url($value);

        if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
            return null;
        }

        if (preg_match('#^/(anmelden|zugang|abmelden)(/|$)#', $parts['path'] ?? '')) {
            return null;
        }

        return $value;
    }

    /** "?ziel=…" for a path that passes, "" otherwise and for the start page, which needs none. */
    public static function query(?string $path): string
    {
        $safe = self::sanitize($path);

        return $safe === null || $safe === '/' ? '' : '?'.self::PARAM.'='.rawurlencode($safe);
    }
}
