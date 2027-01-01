<?php

namespace App\Quotes\Support;

use App\Quotes\Enums\DiscountType;
use App\Quotes\Models\QuoteItem;

/**
 * #412. The Entgelt split by tax rate — § 14 Abs. 4 Nr. 7 UStG — computed in
 * one place, because three callers need exactly the same answer: the quote's
 * own VAT snapshot, the five quote layouts and the portal's quote page, and
 * App\Payments\Support\InvoiceFigures when it shares one installment out over
 * the rates of the quote behind it.
 *
 * Basis points throughout (1900 = 19 %), and the rounding rule is
 * DiscountCalculator's, so a single-rate quote produces the same `vat_amount`
 * this class replaced.
 */
final class VatLines
{
    /**
     * Net and VAT per rate, largest net first.
     *
     * The quote-level discount is shared out over the rates pro rata on their
     * discounted line totals, and the cent the division leaves over goes onto
     * the largest line — so the nets sum to the quote's own `net` exactly and
     * no rate is quietly rounded away.
     *
     * @param  iterable<QuoteItem>  $items
     * @param  int  $time  the hours of an hourly quote, which no line carries
     * @return list<array{rate: int, net: int, vat: int}>
     */
    public static function fromItems(iterable $items, int $defaultRate, int $price, int $time = 0, bool $included = false): array
    {
        $bases = [];

        foreach ($items as $item) {
            $base = $item->discountedLineTotal();

            if ($base === 0 || ! $item->isCharged()) {
                continue;
            }

            $rate = $item->vat_rate ?? $defaultRate;
            $bases[$rate] = ($bases[$rate] ?? 0) + $base;
        }

        if ($time > 0) {
            $bases[$defaultRate] = ($bases[$defaultRate] ?? 0) + $time;
        }

        // Nothing charged on any line — an all-inclusive quote, or one with
        // no lines yet. Still one row at the quote's rate, so a summary chain
        // does not lose its Umsatzsteuer line the moment the net is zero.
        if ($bases === []) {
            return [self::priced($defaultRate, $price, $included)];
        }

        arsort($bases);

        return self::shareOut($bases, $price, $included);
    }

    /**
     * Each rate's amount in the unit the prices were typed in.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $lines
     * @return array<int, int>
     */
    public static function bases(array $lines, bool $included): array
    {
        return array_column(
            array_map(fn (array $line) => ['rate' => $line['rate'], 'amount' => $line['net'] + ($included ? $line['vat'] : 0)], $lines),
            'amount',
            'rate',
        );
    }

    /**
     * The same lines as gross shares of one amount, largest first — what
     * App\Payments\Support\InvoiceFigures divides an installment into. The
     * cent the division leaves over goes onto the largest share, so the
     * shares sum to the installment exactly.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $lines
     * @return array<int, int> rate => gross share
     */
    public static function grossShares(array $lines, int $gross): array
    {
        $weights = [];

        foreach ($lines as $line) {
            $weights[$line['rate']] = ($weights[$line['rate']] ?? 0) + $line['net'] + $line['vat'];
        }

        $total = array_sum($weights);

        if ($total <= 0) {
            return [];
        }

        arsort($weights);

        $shares = [];
        $spent = 0;

        foreach ($weights as $rate => $weight) {
            $shares[$rate] = intdiv($gross * $weight, $total);
            $spent += $shares[$rate];
        }

        $shares[array_key_first($shares)] += $gross - $spent;

        return $shares;
    }

    /**
     * Half-up on the net, then VAT as the remainder, so net + vat === gross
     * by construction for every input rather than for most of them.
     *
     * @return array{rate: int, net: int, vat: int}
     */
    public static function fromGross(int $gross, int $rate): array
    {
        $net = $rate <= 0
            ? $gross
            : intdiv($gross * 10_000 + intdiv(10_000 + $rate, 2), 10_000 + $rate);

        return ['rate' => $rate, 'net' => $net, 'vat' => $gross - $net];
    }

    /** 1900 basis points as "19", for a "USt. 19 %" label. */
    public static function percent(int $rate): string
    {
        return rtrim(rtrim(number_format($rate / 100, 2, ',', '.'), '0'), ',');
    }

    /**
     * @param  array<int, int>  $bases  rate => discounted line total, largest first
     * @return list<array{rate: int, net: int, vat: int}>
     */
    private static function shareOut(array $bases, int $price, bool $included): array
    {
        $subtotal = array_sum($bases);
        $shares = [];

        foreach ($bases as $rate => $base) {
            $shares[$rate] = $subtotal === 0 ? 0 : intdiv($price * $base, $subtotal);
        }

        $shares[array_key_first($shares)] += $price - array_sum($shares);

        return array_map(
            fn (int $rate, int $share) => self::priced($rate, $share, $included),
            array_keys($shares),
            $shares,
        );
    }

    /** @return array{rate: int, net: int, vat: int} */
    private static function priced(int $rate, int $amount, bool $included): array
    {
        return $included ? self::fromGross($amount, $rate) : self::line($rate, $amount);
    }

    /** @return array{rate: int, net: int, vat: int} */
    private static function line(int $rate, int $net): array
    {
        return [
            'rate' => $rate,
            'net' => $net,
            'vat' => DiscountCalculator::resolve($net, DiscountType::Percentage, $rate),
        ];
    }
}
