<?php

namespace App\Payments\Support\Layouts;

use App\Documents\Support\LetterheadPage;
use App\Payments\Support\InvoiceDocument;

/**
 * Das Gegenstück zu App\Quotes\Support\Layouts\LetterheadQuoteLayout.
 * Steuernummer, USt-IdNr. und Bankdaten stehen in der Fußzeile, nicht
 * zusätzlich in Meta-Tabelle und Zahlungsblock.
 */
class LetterheadInvoiceLayout implements InvoiceLayoutRenderer
{
    use RendersInvoiceParts;

    public function render(InvoiceDocument $document, array $mergeData, string $templateBody): string
    {
        $studio = $mergeData['studio'] ?? [];

        $metaRows = array_filter($document->metaRows, fn (array $row) => ! in_array($row[0], ['Steuernummer', 'USt-IdNr.'], true));

        $summary = collect($document->summaryRows())
            ->map(fn (array $row) => '<tr'.($row[2] ? ' class="dlh-total"' : '').'><td>'.e($row[0])
                .'</td><td class="doc-num">'.e($row[1]).'</td></tr>')
            ->implode('');

        return LetterheadPage::render(
            $studio,
            $document->title,
            $metaRows,
            $document->recipient,
            $this->reference($document)
                .$templateBody
                .$this->letter($document->intro)
                .$this->articles($document)
                .'<table class="dlh-summary">'.$summary.'</table>'
                .$this->vatNote($document)
                .$this->letter($document->outro)
                .$this->payment($document, [$studio['bankHolder'] ?? '', 'IBAN '.($studio['bankIban'] ?? ''), 'BIC '.($studio['bankBic'] ?? '')]),
        );
    }

    private function articles(InvoiceDocument $document): string
    {
        return '<table class="dlh-table"><thead><tr><th>#</th><th>Artikel</th><th class="doc-num">Menge</th>'
            .'<th class="doc-num">Preis</th><th class="doc-num">Summe</th></tr></thead><tbody>'
            .$this->articleRows($document).'</tbody></table>';
    }

    private function articleRows(InvoiceDocument $document): string
    {
        if ($document->lines === []) {
            $amount = '<td class="doc-num">'.e($document->sign.$document->gross).'</td>';

            return '<tr><td>1</td><td>'.e($document->description).'</td><td class="doc-num">1</td>'.$amount.$amount.'</tr>';
        }

        $rows = '';
        $number = 0;
        $showRate = count($document->vatLines) > 1;

        foreach ($document->lines as $line) {
            $detail = array_filter([
                $line['discount'] === '' ? null : 'Rabatt '.$line['discount'],
                $showRate && $line['vatRate'] !== '' ? $line['vatRate'] : null,
            ]);

            $rows .= '<tr><td>'.($line['unitPrice'] === '' ? '' : ++$number).'</td><td>'.e($line['title'])
                .($line['description'] === '' ? '' : '<div class="dlh-desc">'.nl2br(e($line['description'])).'</div>')
                .($detail === [] ? '' : '<div class="dlh-desc">'.e(implode(' · ', $detail)).'</div>')
                .'</td><td class="doc-num">'.e($line['quantity']).'</td><td class="doc-num">'.e($line['unitPrice'])
                .'</td><td class="doc-num">'.e($line['total']).'</td></tr>';
        }

        return $rows.$this->lineTotals($document, 5);
    }
}
