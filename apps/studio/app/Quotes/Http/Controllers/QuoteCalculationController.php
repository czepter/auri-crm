<?php

namespace App\Quotes\Http\Controllers;

use App\Enums\Capability;
use App\Models\StudioSettings;
use App\Quotes\Data\QuoteData;
use App\Quotes\Models\Quote;
use App\Quotes\Support\DraftQuote;
use App\Quotes\Support\QuoteFigures;
use App\Tax\Data\TaxContext;
use App\Tax\Support\TaxCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuoteCalculationController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user('staff');
        abort_unless(collect([Capability::ManageQuotes, Capability::ManagePackages, Capability::ManageContracts])->contains(fn (Capability $needed) => $user->can($needed->value)), 403);

        $validated = $request->validate([...DraftQuote::rules(paperRates: true), 'items' => ['array', 'max:500'], 'quote_id' => ['nullable', 'string']]);
        // A saved quote keeps the unit it was written in, whatever the studio types in today.
        $saved = isset($validated['quote_id']) ? Quote::query()->where('public_id', $validated['quote_id'])->firstOrFail() : null;
        abort_if($saved !== null && ! $user->can('view', $saved->case), 403);
        $quote = DraftQuote::from($saved === null ? $validated : [...$validated, 'prices_include_vat' => $saved->prices_include_vat]);

        // An imported document keeps the rate printed on it, whatever the studio charges today.
        $rate = $validated['paper_rate'] ?? null;
        // An invoice takes status and rate from its date of service.
        $context = isset($validated['service_on']) ? TaxContext::for(now(), CarbonImmutable::parse($validated['service_on'])) : null;
        if ($context?->taxed) {
            $rate ??= $context->standard;
        }
        $included = (bool) $quote->prices_include_vat;
        $vat = fn (int $price, $items) => match (true) {
            $context !== null && ! $context->taxed => ['vat_mode' => 'small_business', 'vat_rate' => 0, 'vat_note' => StudioSettings::current()->vat_note, 'vat_amount' => 0],
            $rate === null => Quote::computeVat($price, $items, $quote->vatTime(), $included),
            default => ['vat_mode' => 'standard', 'vat_rate' => (int) $rate, 'vat_note' => null, 'vat_amount' => array_sum(array_column(Quote::rateLines($items, (int) $rate, $price, 0, $included), 'vat'))],
        };

        if ($rate !== null || $context !== null) {
            $price = $quote->priced();
            $quote->fill($vat($price, $quote->items));
            $quote->net = $included ? $price - $quote->vat_amount : $price;
        }

        $data = QuoteData::forPortal($quote);
        $figures = QuoteFigures::of($quote, $vat($quote->priced(), $quote->items));

        $groups = [];
        foreach ($quote->items->groupBy(fn ($item) => $item->getAttribute('group') ?? '')->except(['']) as $group => $items) {
            $part = clone $quote;
            $part->setRelation('items', $items->values());
            $part->fill(['discount_type' => null, 'discount_value' => null, 'hourly_rate' => null]);
            $groups[$group] = QuoteFigures::of($part, $vat($items->filter->isCharged()->sum->discountedLineTotal(), $items))->gross;
        }
        $figures->groups = $groups;

        $current = $vat($quote->priced(), $quote->items);

        return response()->json([
            'quote' => $data,
            'vatSettings' => ['mode' => $current['vat_mode'], 'rate' => $current['vat_rate'], 'note' => $current['vat_note']],
            'figures' => $figures,
            'grossVat' => isset($validated['paper_gross'], $rate) ? (new TaxCalculator)->vatFromGross((int) $validated['paper_gross'], (int) $rate) : null,
        ]);
    }
}
