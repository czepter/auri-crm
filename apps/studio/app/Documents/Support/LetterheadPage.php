<?php

namespace App\Documents\Support;

use Illuminate\Support\Collection;

/**
 * The frame of the Briefkopf layout, shared by the quote and the invoice
 * renderer: sender line, recipient beside title and meta table, and the
 * three-column footer pinned to the page bottom. The footer is
 * position:fixed so Chromium repeats it per page; the table's empty tfoot
 * repeats too and keeps the content clear of it.
 */
final class LetterheadPage
{
    /**
     * @param  array<string, mixed>  $studio  merge data `studio` block
     * @param  list<array{0: string, 1: string}>  $metaRows
     * @param  list<string>  $recipient  plain lines, the first is the name
     */
    public static function render(array $studio, string $title, array $metaRows, array $recipient, string $content): string
    {
        $meta = collect($metaRows)
            ->map(fn (array $row) => '<tr><td>'.e($row[0]).'</td><td>'.e($row[1]).'</td></tr>')
            ->implode('');

        $to = collect($recipient)
            ->map(fn (string $line, int $i) => $i === 0 ? '<strong>'.e($line).'</strong>' : e($line))
            ->implode('<br>');

        return '<div class="doc-layout-letterhead">'
            .'<table class="dlh-page"><tbody><tr><td>'
            .'<div class="dlh-sender">'.e(collect([$studio['name'] ?? '', self::addressLines($studio)->implode(' - ')])->filter()->implode(', ')).'</div>'
            .'<div class="dlh-head"><div class="dlh-to">'.$to.'</div>'
            .'<div class="dlh-info"><div class="dlh-title">'.e(mb_strtoupper($title)).'</div>'
            .'<table class="dlh-meta">'.$meta.'</table></div></div>'
            .$content
            .'</td></tr></tbody><tfoot><tr><td><div class="dlh-spacer"></div></td></tr></tfoot></table>'
            .self::footer($studio)
            .'</div>';
    }

    /**
     * @param  array<string, mixed>  $studio
     * @return Collection<int, string>
     */
    private static function addressLines(array $studio): Collection
    {
        return collect([$studio['street'] ?? '', trim(($studio['postcode'] ?? '').' '.($studio['city'] ?? ''))])->filter();
    }

    /** @param array<string, mixed> $studio */
    private static function footer(array $studio): string
    {
        $columns = [
            collect(['<strong>'.e($studio['name'] ?? '').'</strong>', ...self::addressLines($studio)->map(fn (string $line) => e($line))]),
            self::labelled($studio, ['email' => 'E-Mail', 'website' => 'Webseite', 'taxNumber' => 'Steuernummer', 'vatId' => 'USt-IdNr.']),
            self::labelled($studio, ['bankHolder' => 'Kontoinhaber', 'bankIban' => 'IBAN', 'bankBic' => 'BIC']),
        ];

        return '<div class="dlh-footer">'
            .collect($columns)->map(fn ($lines) => '<div>'.$lines->implode('<br>').'</div>')->implode('')
            .'</div>';
    }

    /**
     * @param  array<string, mixed>  $studio
     * @param  array<string, string>  $labels  studio key => label
     * @return Collection<int, string>
     */
    private static function labelled(array $studio, array $labels): Collection
    {
        return collect($labels)
            ->filter(fn (string $label, string $key) => ($studio[$key] ?? '') !== '')
            ->map(fn (string $label, string $key) => '<strong>'.e($label).':</strong> '.e($studio[$key]))
            ->values();
    }
}
