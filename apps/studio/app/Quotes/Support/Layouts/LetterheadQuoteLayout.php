<?php

namespace App\Quotes\Support\Layouts;

use App\Documents\Support\LetterheadPage;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Tax\Support\TaxRates;
use Illuminate\Support\Number;

/**
 * Reference: apps/studio/resources/js/admin/pages/Settings/previews/
 * QuoteLayoutSample.vue, "Briefkopf" story. Logo rechts, Absenderzeile über
 * dem Empfänger, Titel mit Meta-Tabelle rechts, Fußzeile in drei Spalten.
 */
class LetterheadQuoteLayout implements QuoteLayoutRenderer
{
    public function render(Quote $quote, array $mergeData, string $templateBody, string $appendix): string
    {
        return LetterheadPage::render(
            $mergeData['studio'] ?? [],
            'Angebot',
            array_values(array_filter([
                ['Angebotsnummer', (string) $quote->number],
                ['Angebotsdatum', $quote->issuedAt()?->format('d.m.Y') ?? ''],
                ['Gültig bis', $quote->valid_until?->format('d.m.Y') ?? ''],
            ], fn (array $row) => $row[1] !== '')),
            $this->recipient($quote),
            $templateBody.$this->items($quote).$appendix,
        );
    }

    /** @return list<string> */
    private function recipient(Quote $quote): array
    {
        $name = $quote->recipientContact?->name;

        if ($name === null) {
            return [];
        }

        return array_values(array_filter([
            $name,
            $quote->recipient_street,
            trim(($quote->recipient_postcode ?? '').' '.($quote->recipient_city ?? '')),
        ]));
    }

    private function items(Quote $quote): string
    {
        $rows = '';

        foreach ($quote->items->values() as $i => $item) {
            /** @var QuoteItem $item */
            $rows .= '<tr><td>'.($i + 1).'</td><td>'.e($item->label())
                .($item->description === null ? '' : '<div class="dlh-desc">'.nl2br(e($item->description)).'</div>')
                .'</td><td class="doc-num">'.$item->quantity.'</td><td class="doc-num">'
                .($item->isIncluded() ? '' : $this->money((int) $item->unit_price))
                .'</td><td class="doc-num">'
                .($item->isIncluded() ? 'inklusive' : $this->money($item->discountedLineTotal()))
                .'</td></tr>';
        }

        if ($quote->vat_mode !== 'standard') {
            $summary = '';

            if ($quote->discount_amount > 0) {
                $summary .= '<tr><td>Zwischensumme</td><td class="doc-num">'.$this->money($quote->subtotal()).'</td></tr>';
                $summary .= '<tr><td>Rabatt</td><td class="doc-num">−'.$this->money($quote->discount_amount).'</td></tr>';
            }

            $summary .= '<tr class="dlh-total"><td>Gesamtbetrag</td><td class="doc-num">'.$this->money($quote->net).'</td></tr>';
        } else {
            $summary = '<tr><td>Zwischensumme</td><td class="doc-num">'.$this->money($quote->subtotal()).'</td></tr>';

            if ($quote->discount_amount > 0) {
                $summary .= '<tr><td>Rabatt</td><td class="doc-num">−'.$this->money($quote->discount_amount).'</td></tr>';
            }

            if ($quote->discount_amount > 0 || $quote->prices_include_vat) {
                $summary .= '<tr><td>Netto</td><td class="doc-num">'.$this->money($quote->net).'</td></tr>';
            }

            foreach ($quote->vatLines() as $line) {
                $summary .= '<tr><td>'.($quote->prices_include_vat ? 'enthaltene ' : '').'USt. '.TaxRates::percent($line['rate']).' %</td><td class="doc-num">'.$this->money($line['vat']).'</td></tr>';
            }
            $summary .= '<tr class="dlh-total"><td>Gesamtbetrag</td><td class="doc-num">'.$this->money($quote->net + ($quote->vat_amount ?? 0)).'</td></tr>';
        }

        return '<table class="dlh-table"><thead><tr><th>#</th><th>Artikel</th><th class="doc-num">Menge</th>'
            .'<th class="doc-num">Preis</th><th class="doc-num">Summe</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<table class="dlh-summary">'.$summary.'</table>';
    }

    private function money(int $minorUnits): string
    {
        return Number::currency($minorUnits / 100, in: 'EUR', locale: 'de');
    }
}
