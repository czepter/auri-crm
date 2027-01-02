<?php

namespace App\Tax\Support;

use App\Tax\Data\FinalTax;
use App\Tax\Data\Priced;
use App\Tax\Data\TaxContext;
use App\Tax\Data\TaxLine;
use App\Tax\Enums\TaxCategory;

/**
 * ADR-0006: the only place that computes VAT. Cents and basis points, half-up,
 * mirrored for negative values.
 */
final class TaxCalculator
{
    private const BASIS = 10_000;

    public function vatFromGross(int $gross, int $rate): int
    {
        return $gross - $this->divide($gross * self::BASIS, self::BASIS + $rate);
    }

    public function vatFromNet(int $net, int $rate): int
    {
        return $this->divide($net * $rate, self::BASIS);
    }

    /** @return array{rate: int, net: int, vat: int} */
    public function splitGross(int $gross, int $rate): array
    {
        $vat = $this->vatFromGross($gross, $rate);

        return ['rate' => $rate, 'net' => $gross - $vat, 'vat' => $vat];
    }

    /**
     * $price shared over the rates pro rata on their line totals, the leftover
     * cent on the largest, so the shares sum to it exactly. $included: line
     * totals and $price are end prices.
     *
     * @param  array<int, int>  $bases  rate => discounted line total
     * @return list<array{rate: int, net: int, vat: int}>
     */
    public function byRate(array $bases, int $price, bool $included): array
    {
        arsort($bases);
        $total = array_sum($bases);
        $shares = array_map(fn (int $base) => $total === 0 ? 0 : intdiv($price * $base, $total), $bases);
        $shares[array_key_first($shares)] += $price - array_sum($shares);

        return array_map(
            fn (int $rate, int $share) => $included
                ? $this->splitGross($share, $rate)
                : ['rate' => $rate, 'net' => $share, 'vat' => $this->vatFromNet($share, $rate)],
            array_keys($shares),
            $shares,
        );
    }

    /**
     * Each rate's amount in the unit the prices were typed in.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $lines
     * @return array<int, int>
     */
    public function bases(array $lines, bool $included): array
    {
        $bases = [];
        foreach ($lines as $line) {
            $bases[$line['rate']] = $line['net'] + ($included ? $line['vat'] : 0);
        }

        return $bases;
    }

    /**
     * One amount divided over the gross of rate lines, largest first.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $lines
     * @return array<int, int> rate => gross share
     */
    public function grossShares(array $lines, int $gross): array
    {
        $weights = [];
        foreach ($lines as $line) {
            $weights[$line['rate']] = ($weights[$line['rate']] ?? 0) + $line['net'] + $line['vat'];
        }

        if (array_sum($weights) <= 0) {
            return [];
        }

        arsort($weights);
        $shares = array_map(fn (int $weight) => intdiv($gross * $weight, array_sum($weights)), $weights);
        $shares[array_key_first($shares)] += $gross - array_sum($shares);

        return $shares;
    }

    /**
     * R1, R2, R7. `amount` is a line total after its own discount, gross where
     * $includesVat; $discount is the document discount in the same unit.
     *
     * @param  list<array{category: TaxCategory, amount: int}>  $lines
     */
    public function price(array $lines, bool $includesVat, TaxContext $context, int $discount = 0): Priced
    {
        $bases = [];
        foreach ($lines as $line) {
            $key = $line['category']->value;
            $bases[$key] = ($bases[$key] ?? 0) + $line['amount'];
        }
        arsort($bases);

        $subtotal = array_sum($bases);
        $total = $subtotal - max(0, min($discount, $subtotal));
        $discounted = array_map(fn (int $base) => $subtotal === 0 ? 0 : intdiv($total * $base, $subtotal), $bases);
        if ($discounted !== []) {
            $discounted[array_key_first($discounted)] += $total - array_sum($discounted);
        }

        $byCategory = [];
        foreach ($discounted as $key => $amount) {
            $category = TaxCategory::from($key);
            $rate = $context->rate($category);
            $byCategory[$key] = $includesVat
                ? TaxLine::ofGross($category, $rate, $amount, $this->vatFromGross($amount, $rate))
                : new TaxLine($category, $rate, $amount, $this->vatFromNet($amount, $rate));
        }

        $seen = $spent = $taxed = [];
        $positions = [];
        foreach ($lines as $line) {
            $key = $line['category']->value;
            $seen[$key] = ($seen[$key] ?? 0) + $line['amount'];
            $cumulative = $bases[$key] === 0 ? 0 : $this->divide($seen[$key] * $discounted[$key], $bases[$key]);
            $cumulativeVat = $discounted[$key] === 0 ? 0 : $this->divide($cumulative * $byCategory[$key]->vat, $discounted[$key]);
            $amount = $cumulative - ($spent[$key] ?? 0);
            $vat = $cumulativeVat - ($taxed[$key] ?? 0);
            [$spent[$key], $taxed[$key]] = [$cumulative, $cumulativeVat];

            $rate = $byCategory[$key]->rate;
            $positions[] = $includesVat
                ? TaxLine::ofGross($line['category'], $rate, $amount, $vat)
                : new TaxLine($line['category'], $rate, $amount, $vat);
        }

        return new Priced($positions, array_values($byCategory));
    }

    /**
     * R3: the gross stays, the VAT is taken out of it at today's rate.
     *
     * @param  array<string, int>  $grossByCategory
     * @return list<TaxLine>
     */
    public function reprice(array $grossByCategory, TaxContext $context): array
    {
        $lines = [];
        foreach ($grossByCategory as $key => $gross) {
            $category = TaxCategory::from($key);
            $rate = $context->rate($category);
            $lines[] = TaxLine::ofGross($category, $rate, $gross, $this->vatFromGross($gross, $rate));
        }

        return $lines;
    }

    /**
     * R4: the share of every category comes out of what is still open in it,
     * and its VAT is what the booked gross plus the share carries beyond the
     * VAT already booked at that rate.
     *
     * @param  array<string, int>  $target  category => gross of the whole order
     * @param  list<TaxLine>  $booked
     * @return list<TaxLine>
     */
    public function installment(int $amount, array $target, array $booked, TaxContext $context): array
    {
        // A § 19 payment has no rate of its own, so it covers every category in proportion.
        $paid = $this->apportion(array_sum(array_map(fn (TaxLine $line) => $this->untaxed($line, $context) ? $line->gross() : 0, $booked)), $target);
        $booked = array_filter($booked, fn (TaxLine $line) => ! $this->untaxed($line, $context));

        $open = [];
        foreach ($target as $key => $gross) {
            $open[$key] = max(0, $gross - $this->gross($booked, $key) - $paid[$key]);
        }

        $lines = [];
        foreach ($this->apportion($amount, array_sum($open) > 0 ? $open : $target) as $key => $share) {
            if ($share === 0) {
                continue;
            }

            $category = TaxCategory::from($key);
            $rate = $context->rate($category);
            $same = array_filter($booked, fn (TaxLine $line) => $line->category === $category && $line->rate === $rate);
            $vat = $this->vatFromGross($this->gross($same, $key) + $share, $rate) - $this->vat($same, $key);
            $lines[] = TaxLine::ofGross($category, $rate, $share, $vat);
        }

        return $lines;
    }

    /**
     * R5: the VAT of the whole minus what earlier documents carry. Payments
     * taken under § 19 UStG reduce only the amount due.
     *
     * @param  array<string, int>  $target
     * @param  list<TaxLine>  $booked
     */
    public function final(int $amount, array $target, array $booked, TaxContext $context): FinalTax
    {
        $offset = array_sum(array_map(fn (TaxLine $line) => $this->untaxed($line, $context) ? $line->gross() : 0, $booked));
        $deducted = array_filter($booked, fn (TaxLine $line) => ! $this->untaxed($line, $context));

        $deviation = $amount - (array_sum($target) - array_sum(array_map(fn (TaxLine $line) => $line->gross(), $booked)));
        foreach ($this->apportion(abs($deviation), $target) as $key => $share) {
            $target[$key] += $deviation < 0 ? -$share : $share;
        }

        $lines = [];
        foreach ($target as $key => $gross) {
            $category = TaxCategory::from($key);
            $rate = $context->rate($category);
            $open = $gross - $this->gross($deducted, $key);
            $vat = $this->vatFromGross($gross, $rate) - $this->vat($deducted, $key);

            if ($open !== 0 || $vat !== 0) {
                $lines[] = TaxLine::ofGross($category, $rate, $open, $vat);
            }
        }

        return new FinalTax($lines, $offset);
    }

    /**
     * R8: by what is still open per category and rate, at the ratio of the
     * stored VAT, so a full credit carries exactly the invoiced VAT.
     *
     * @param  list<TaxLine>  $invoiced
     * @param  list<TaxLine>  $credited
     * @return list<TaxLine>
     */
    public function credit(array $invoiced, array $credited, int $amount): array
    {
        $groups = [];
        foreach (['invoiced' => $invoiced, 'credited' => $credited] as $side => $lines) {
            foreach ($lines as $line) {
                $key = $line->category->value.'|'.$line->rate;
                $groups[$key] ??= ['category' => $line->category, 'rate' => $line->rate, 'invoiced' => [0, 0], 'credited' => [0, 0]];
                $groups[$key][$side][0] += $line->gross();
                $groups[$key][$side][1] += $line->vat;
            }
        }

        $open = array_map(fn (array $group) => max(0, $group['invoiced'][0] - $group['credited'][0]), $groups);

        $result = [];
        foreach ($this->apportion($amount, $open) as $key => $share) {
            ['category' => $category, 'rate' => $rate, 'invoiced' => $was, 'credited' => $done] = $groups[$key];

            if ($share === 0 || $was[0] === 0) {
                continue;
            }

            $vat = $this->divide(($done[0] + $share) * $was[1], $was[0]) - $done[1];
            $result[] = TaxLine::ofGross($category, $rate, $share, $vat);
        }

        return $result;
    }

    /**
     * Largest remainder, so no share is negative and the shares sum exactly.
     *
     * @param  array<string, int>  $weights
     * @return array<string, int>
     */
    private function apportion(int $amount, array $weights): array
    {
        $total = array_sum($weights);

        if ($total <= 0) {
            return array_map(fn () => 0, $weights);
        }

        $shares = $remainders = [];
        foreach ($weights as $key => $weight) {
            $shares[$key] = intdiv($amount * $weight, $total);
            $remainders[$key] = ($amount * $weight) % $total;
        }

        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $amount - array_sum($shares)) as $key) {
            $shares[$key]++;
        }

        return $shares;
    }

    private function untaxed(TaxLine $line, TaxContext $context): bool
    {
        return $context->taxed && $line->rate === 0 && $line->category !== TaxCategory::Zero;
    }

    /** @param  array<TaxLine>  $lines */
    private function gross(array $lines, string $category): int
    {
        return array_sum(array_map(fn (TaxLine $line) => $line->category->value === $category ? $line->gross() : 0, $lines));
    }

    /** @param  array<TaxLine>  $lines */
    private function vat(array $lines, string $category): int
    {
        return array_sum(array_map(fn (TaxLine $line) => $line->category->value === $category ? $line->vat : 0, $lines));
    }

    private function divide(int $numerator, int $denominator): int
    {
        $rounded = intdiv(abs($numerator) * 2 + $denominator, $denominator * 2);

        return $numerator < 0 ? -$rounded : $rounded;
    }
}
