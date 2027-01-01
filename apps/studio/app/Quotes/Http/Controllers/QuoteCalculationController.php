<?php

namespace App\Quotes\Http\Controllers;

use App\Quotes\Data\QuoteData;
use App\Quotes\Models\Quote;
use App\Quotes\Support\DraftQuote;
use App\Quotes\Support\QuoteFigures;
use App\Quotes\Support\VatLines;
use App\Tax\Support\TaxCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuoteCalculationController
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate(DraftQuote::rules(paperRates: true));
        $quote = DraftQuote::from($validated);

        // An imported document keeps the rate printed on it, whatever the studio charges today.
        $rate = $validated['paper_rate'] ?? null;
        $vat = fn (int $net, $items) => $rate === null
            ? Quote::computeVat($net, $items, $quote->vatTime())
            : ['vat_mode' => 'standard', 'vat_rate' => (int) $rate, 'vat_note' => null, 'vat_amount' => array_sum(array_column(VatLines::fromItems($items, (int) $rate, $net), 'vat'))];

        if ($rate !== null) {
            $quote->fill($vat($quote->net, $quote->items));
        }

        $data = QuoteData::forPortal($quote);
        $figures = QuoteFigures::of($quote, $vat($quote->net, $quote->items));

        $groups = [];
        foreach ($quote->items->groupBy(fn ($item) => $item->getAttribute('group') ?? '')->except(['']) as $group => $items) {
            $part = clone $quote;
            $part->setRelation('items', $items->values());
            $part->fill(['discount_type' => null, 'discount_value' => null, 'hourly_rate' => null]);
            $groups[$group] = QuoteFigures::of($part, $vat($items->filter->isCharged()->sum->discountedLineTotal(), $items))->gross;
        }
        $figures->groups = $groups;

        return response()->json([
            'quote' => $data,
            'figures' => $figures,
            'grossVat' => isset($validated['paper_gross'], $rate) ? (new TaxCalculator)->vatFromGross((int) $validated['paper_gross'], (int) $rate) : null,
        ]);
    }
}
