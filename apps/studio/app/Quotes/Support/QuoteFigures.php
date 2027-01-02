<?php

namespace App\Quotes\Support;

use App\Quotes\Data\QuoteFiguresData;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use Illuminate\Http\Request;

final class QuoteFigures
{
    /** The client's slider position on a sent quote, at the rate frozen with it. */
    public static function choice(Quote $quote, Request $request): QuoteFiguresData
    {
        $input = $request->validate(['hours' => ['nullable', 'integer', 'min:0', 'max:2000'], 'items' => ['nullable', 'string', 'max:4000']]);

        return self::asClient($quote, self::of(
            $quote,
            ['vat_mode' => (string) $quote->vat_mode, 'vat_rate' => (int) $quote->vat_rate],
            isset($input['hours']) ? (int) $input['hours'] : null,
            $request->has('items') ? array_values(array_filter(explode(',', (string) ($input['items'] ?? '')))) : null,
        ));
    }

    /** A hidden discount leaves the server only inside the prices. */
    public static function asClient(Quote $quote, QuoteFiguresData $figures): QuoteFiguresData
    {
        if ($quote->discount_hidden && $figures->discountAmount > 0) {
            $figures->lines = $figures->shown;
            $figures->subtotal -= $figures->discountAmount;
            $figures->discountAmount = 0;
        }

        return $figures;
    }

    /**
     * @param  array{vat_mode: string, vat_rate: int}  $vat
     * @param  ?list<string>  $selected  public ids of the blocks the client switched on; null keeps the stored choice
     */
    public static function of(Quote $quote, array $vat, ?int $hours = null, ?array $selected = null): QuoteFiguresData
    {
        $items = $quote->items->values()->map(function (QuoteItem $item) use ($selected): QuoteItem {
            $copy = clone $item;

            if ($selected !== null && $copy->selectable) {
                $copy->selected = in_array($copy->public_id, $selected, true);
            }

            return $copy;
        });

        $hours = $quote->hasSlider() ? (int) ($hours ?? $quote->hours ?? $quote->min_hours) : 0;
        $timeAmount = $quote->timeAmount($hours);
        $subtotal = $timeAmount + $items->filter->isCharged()->sum(fn (QuoteItem $item) => $item->discountedLineTotal());
        $price = $quote->isImported() ? (int) $quote->net : $subtotal - DiscountCalculator::resolve($subtotal, $quote->discount_type, $quote->discount_value);
        $included = (bool) $quote->prices_include_vat;

        $vatLines = match (true) {
            $vat['vat_mode'] !== 'standard' => [],
            $quote->isImported() => $quote->vatLines(),
            default => Quote::rateLines($items, (int) $vat['vat_rate'], $price, $quote->vatTime($hours), $included),
        };
        $vatAmount = array_sum(array_column($vatLines, 'vat'));
        $net = $included ? $price - $vatAmount : $price;
        $gross = $net + $vatAmount;

        $hidden = $quote->discount_hidden && $price < $subtotal && $subtotal > 0;
        $show = fn (int $amount): int => $hidden ? (int) round($amount * $price / $subtotal) : $amount;

        $choice = clone $quote;
        $choice->setRelation('items', $items);

        return new QuoteFiguresData(
            lines: $items->map(fn (QuoteItem $item) => $item->discountedLineTotal())->all(),
            shown: $items->map(fn (QuoteItem $item) => $show($item->discountedLineTotal()))->all(),
            subtotal: $subtotal,
            discountAmount: $subtotal - $price,
            net: $net,
            vatLines: $vatLines,
            vatAmount: $vatAmount,
            gross: $gross,
            timeAmount: $show($timeAmount),
            hourlyRate: $show((int) $quote->hourly_rate),
            stages: array_map(
                fn (array $row) => ['label' => $row['label'], 'amount' => $row['amount']],
                PaymentStageSplitter::split($gross, $quote->paymentStages),
            ),
            span: [
                'min' => QuoteRange::min($choice),
                'preselected' => QuoteRange::preselected($choice),
                'max' => QuoteRange::max($choice),
            ],
        );
    }
}
