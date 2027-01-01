<?php

namespace App\Quotes\Http\Controllers;

use App\Quotes\Data\QuoteData;
use App\Quotes\Models\Quote;
use App\Quotes\Support\DraftQuote;
use App\Quotes\Support\QuoteFigures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuoteCalculationController
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate(DraftQuote::rules(paperRates: true));
        $quote = DraftQuote::from($validated);

        $data = QuoteData::forPortal($quote);
        $figures = QuoteFigures::of($quote, Quote::computeVat($quote->net, $quote->items, $quote->vatTime()));

        $groups = [];
        foreach ($quote->items->groupBy(fn ($item) => $item->getAttribute('group') ?? '')->except(['']) as $group => $items) {
            $part = clone $quote;
            $part->setRelation('items', $items->values());
            $part->fill(['discount_type' => null, 'discount_value' => null, 'hourly_rate' => null]);
            $groups[$group] = QuoteFigures::of($part, Quote::computeVat($items->filter->isCharged()->sum->discountedLineTotal(), $items))->gross;
        }
        $figures->groups = $groups;

        return response()->json(['quote' => $data, 'figures' => $figures]);
    }
}
