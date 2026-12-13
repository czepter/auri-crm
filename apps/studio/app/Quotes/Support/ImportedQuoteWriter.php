<?php

namespace App\Quotes\Support;

use App\Crm\Models\ClientCase;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use Carbon\CarbonImmutable;

/**
 * Writes the columns and items of an imported quote. Shared by ImportQuote and
 * UpdateImportedQuote, which replace items instead of updating them.
 */
final class ImportedQuoteWriter
{
    /** The day at noon UTC, so day and year read the same in every timezone. */
    public static function noon(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day, 'UTC')->setTime(12, 0);
    }

    /**
     * @param  array<string, mixed>  $data  validated request
     * @param  array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}  $resolved
     */
    public static function fill(Quote $quote, array $data, array $resolved, ClientCase $project): void
    {
        $items = collect($resolved['items'])->map(function (array $item) {
            $line = new QuoteItem($item);
            $line->discount_amount = $line->resolveDiscountAmount();

            return $line;
        });
        $discountType = DiscountType::tryFrom($data['discount_type'] ?? '');
        $discountValue = isset($data['discount_value']) ? (int) $data['discount_value'] : null;
        $totals = Quote::computeTotals($items, $discountType, $discountValue);
        $lines = $resolved['lines'];
        $accepted = $data['status'] === 'accepted' && isset($data['accepted_on']);

        $quote->forceFill([
            'case_id' => $project->id,
            'number' => $data['number'],
            'status' => $data['status'],
            'pricing_mode' => PricingMode::Classic,
            'sent_at' => self::noon($data['sent_on']),
            'valid_until' => $data['valid_until'] ?? null,
            'accepted_at' => $accepted ? self::noon($data['accepted_on']) : null,
            'total' => $totals['total'],
            'discount_amount' => $totals['discount_amount'],
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'net' => array_sum(array_column($lines, 'net')),
            'vat_mode' => 'standard',
            'vat_rate' => $lines[0]['rate'],
            'vat_note' => null,
            'vat_amount' => array_sum(array_column($lines, 'vat')),
            'tax_lines' => $lines,
        ]);
    }

    /**
     * @param  array{items: list<array<string, mixed>>}  $resolved
     */
    public static function writeItems(Quote $quote, array $resolved): void
    {
        foreach ($resolved['items'] as $index => $item) {
            $quote->items()->create([...$item, 'sort_order' => $index]);
        }
    }
}
