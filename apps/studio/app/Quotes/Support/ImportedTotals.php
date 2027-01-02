<?php

namespace App\Quotes\Support;

use App\Quotes\Enums\DiscountType;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Tax\Support\TaxCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * What an imported invoice or quote stores: its items with explicit rates and its
 * frozen VAT lines. `total` is the gross on the paper and always wins; the
 * items only have to agree with it up to the rounding of the old system.
 * Studio settings are never read, so a later change of the studio's VAT mode
 * cannot reach an old document.
 */
final class ImportedTotals
{
    /**
     * @param  array<string, mixed>  $input  validated request
     * @return array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}
     */
    public static function resolve(array $input, string $number, ?string $quickTitle = null): array
    {
        $total = (int) $input['total'];
        $given = $input['items'] ?? [];
        $items = $given === [] ? self::quickItem($input, $quickTitle ?? __('payments.importQuickTitle', ['number' => $number])) : self::explicit($given, $input['vat_rate'] ?? null);
        $tolerance = max(2, count($items));

        $computed = $given === [] ? null : self::computedLines($items, $input);

        if ($computed !== null) {
            $gross = array_sum(array_column($computed, 'net')) + array_sum(array_column($computed, 'vat'));

            if (abs($gross - $total) > $tolerance) {
                throw ValidationException::withMessages(['total' => __('payments.importItemsDiffer', ['amount' => self::euros($gross)])]);
            }
        }

        $lines = match (true) {
            isset($input['tax_lines']) => self::given($input['tax_lines'], $total, $tolerance),
            $computed === null => [self::line($total, (int) $input['vat_rate'])],
            default => self::shared($computed, $total),
        };

        if ($given === []) {
            $items[0]['unit_price'] = array_sum(array_column($lines, 'net'));
            $items[0]['vat_rate'] = $lines[0]['rate'];
        }

        return ['items' => $items, 'lines' => $lines];
    }

    /**
     * Items, discount and total as stored: the frozen lines stay, or a few cents
     * the items compute differently would rewrite what the paper says.
     *
     * @param  array<string, mixed>  $data
     * @param  array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}  $resolved
     * @param  iterable<Model>  $items  the stored items
     * @param  ?list<array{rate: int, net: int, vat: int}>  $lines  the stored lines
     * @return array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}
     */
    public static function keepFrozen(array $data, array $resolved, iterable $items, ?array $lines, int $total, ?DiscountType $discountType, ?int $discountValue): array
    {
        $keys = ['title', 'description', 'quantity', 'unit_price', 'vat_rate', 'discount_type', 'discount_value'];
        $stored = collect($items)->map(fn ($item) => [...$item->only($keys), 'discount_type' => $item->discount_type?->value])->all();

        // A multipart update brings numbers as strings.
        $discount = isset($data['discount_value']) ? (int) $data['discount_value'] : null;

        $unchanged = ! isset($data['tax_lines'])
            && $lines !== null
            && (int) $data['total'] === $total
            && ($data['discount_type'] ?? null) === $discountType?->value
            && $discount === $discountValue
            && $stored == array_map(fn (array $item) => array_intersect_key($item, array_flip($keys)), $resolved['items']);

        return $unchanged ? [...$resolved, 'lines' => $lines] : $resolved;
    }

    public static function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }

    /** @return list<array<string, mixed>> */
    private static function quickItem(array $input, string $title): array
    {
        return [['title' => $title, 'description' => null, 'quantity' => 1, 'unit_price' => 0, 'vat_rate' => $input['vat_rate'] ?? 0, 'discount_type' => null, 'discount_value' => null]];
    }

    /** @return list<array<string, mixed>> */
    private static function explicit(array $items, ?int $fallback): array
    {
        $rows = [];

        foreach (array_values($items) as $index => $item) {
            $rate = $item['vat_rate'] ?? $fallback;

            if ($rate === null) {
                throw ValidationException::withMessages(["items.{$index}.vat_rate" => __('validation.required', ['attribute' => __('validation.attributes.vat_rate')])]);
            }

            $rows[] = [
                'title' => $item['title'],
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'vat_rate' => (int) $rate,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? null,
            ];
        }

        return $rows;
    }

    /** @return list<array{rate: int, net: int, vat: int}> */
    private static function computedLines(array $items, array $input): array
    {
        $lines = collect($items)->map(function (array $item) {
            $line = new QuoteItem($item);
            $line->discount_amount = $line->resolveDiscountAmount();

            return $line;
        });
        $net = Quote::computeTotals($lines, DiscountType::tryFrom($input['discount_type'] ?? ''), $input['discount_value'] ?? null)['net'];

        return Quote::rateLines($lines, (int) ($input['vat_rate'] ?? $items[0]['vat_rate']), $net);
    }

    /**
     * The computed lines, scaled to the gross on the paper.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $computed
     * @return list<array{rate: int, net: int, vat: int}>
     */
    private static function shared(array $computed, int $total): array
    {
        $gross = array_sum(array_column($computed, 'net')) + array_sum(array_column($computed, 'vat'));

        if ($gross === $total) {
            return $computed;
        }

        $shares = (new TaxCalculator)->grossShares($computed, $total);

        if ($shares === []) {
            throw ValidationException::withMessages(['total' => __('payments.importItemsDiffer', ['amount' => self::euros($gross)])]);
        }

        return array_map(fn (int $rate, int $share) => self::line($share, $rate), array_keys($shares), $shares);
    }

    /**
     * @param  list<array{rate: int, net: int, vat: int}>  $lines
     * @return list<array{rate: int, net: int, vat: int}>
     */
    private static function given(array $lines, int $total, int $tolerance): array
    {
        $lines = array_map(fn (array $line) => ['rate' => (int) $line['rate'], 'net' => (int) $line['net'], 'vat' => (int) $line['vat']], array_values($lines));
        $sum = array_sum(array_column($lines, 'net')) + array_sum(array_column($lines, 'vat'));

        if ($sum !== $total) {
            throw ValidationException::withMessages(['tax_lines' => __('payments.importTaxLinesDiffer', ['amount' => self::euros($sum)])]);
        }

        foreach ($lines as $line) {
            if (abs($line['vat'] - (int) round($line['net'] * $line['rate'] / 10_000)) > $tolerance) {
                throw ValidationException::withMessages(['tax_lines' => __('payments.importVatMismatch')]);
            }
        }

        usort($lines, fn (array $a, array $b) => $b['net'] <=> $a['net']);

        return $lines;
    }

    /** @return array{rate: int, net: int, vat: int} */
    private static function line(int $gross, int $rate): array
    {
        return (new TaxCalculator)->splitGross($gross, $rate);
    }
}
