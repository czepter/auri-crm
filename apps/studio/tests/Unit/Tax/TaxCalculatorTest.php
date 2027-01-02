<?php

use App\Tax\Data\TaxContext;
use App\Tax\Data\TaxLine;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxCalculator;

function taxed(int $standard = 1900): TaxContext
{
    return new TaxContext(true, $standard, 700);
}

/** @param  list<TaxLine>  $lines  @return array<string, array{int, int}> [gross, vat] per category */
function byCategory(array $lines): array
{
    $out = [];
    foreach ($lines as $line) {
        $key = $line->category->value;
        $out[$key] = [($out[$key][0] ?? 0) + $line->gross(), ($out[$key][1] ?? 0) + $line->vat];
    }

    return $out;
}

$basis = ['standard' => 100_000, 'reduced' => 10_000];

it('C1 splits two halves over both rates and closes on the total', function () use ($basis) {
    $first = (new TaxCalculator)->installment(55_000, $basis, [], taxed());
    $second = (new TaxCalculator)->installment(55_000, $basis, $first, taxed());

    expect(byCategory($first))->toBe(['standard' => [50_000, 7_983], 'reduced' => [5_000, 327]])
        ->and(byCategory($second))->toBe(['standard' => [50_000, 7_983], 'reduced' => [5_000, 327]]);
});

it('C2 to C4 rounds on what is booked, whatever the order', function () {
    $run = function (array $amounts) {
        $booked = $vats = [];
        foreach ($amounts as $amount) {
            $lines = (new TaxCalculator)->installment($amount, ['standard' => 10_000], $booked, taxed());
            $booked = [...$booked, ...$lines];
            $vats[] = $lines[0]->vat;
        }

        return $vats;
    };

    expect($run([5_000, 5_000]))->toBe([798, 799])
        ->and($run([3_333, 3_333, 3_334]))->toBe([532, 532, 533]);
});

it('C5 taxes a later addition against what is already booked', function () {
    $booked = [new TaxLine(TaxCategory::Standard, 1900, 84_034, 15_966)];
    $lines = (new TaxCalculator)->installment(20_000, ['standard' => 120_000], $booked, taxed());

    expect($lines[0]->vat)->toBe(3_194);
});

it('C6 gives the zero rate its own share', function () use ($basis) {
    $first = (new TaxCalculator)->installment(55_000, $basis, [], taxed());
    $second = (new TaxCalculator)->installment(60_000, [...$basis, 'zero' => 5_000], $first, taxed());

    expect(byCategory($second))->toBe(['standard' => [50_000, 7_983], 'reduced' => [5_000, 327], 'zero' => [5_000, 0]]);
});

it('C7 and C8 credits by the stored VAT and closes on it', function () use ($basis) {
    $calc = new TaxCalculator;
    $invoiced = $calc->installment(55_000, $basis, [], taxed());

    expect(byCategory($calc->credit($invoiced, [], 55_000)))->toBe(['standard' => [50_000, 7_983], 'reduced' => [5_000, 327]]);

    $first = $calc->credit($invoiced, [], 20_000);
    $second = $calc->credit($invoiced, $first, 35_000);

    expect(byCategory($first))->toBe(['standard' => [18_182, 2_903], 'reduced' => [1_818, 119]])
        ->and(byCategory($second))->toBe(['standard' => [31_818, 5_080], 'reduced' => [3_182, 208]]);
});

it('C10 taxes the whole service on the final and offsets the small-business payment', function () {
    $booked = [new TaxLine(TaxCategory::Standard, 0, 55_000, 0)];
    $final = (new TaxCalculator)->final(45_000, ['standard' => 100_000], $booked, taxed());

    expect(byCategory($final->lines))->toBe(['standard' => [100_000, 15_966]])
        ->and($final->offset)->toBe(55_000)
        ->and($final->payable())->toBe(45_000);
});

it('C11 deducts a taxed interim invoice and offsets the untaxed one', function () {
    $calc = new TaxCalculator;
    $small = new TaxLine(TaxCategory::Standard, 0, 55_000, 0);
    $interim = $calc->installment(30_000, ['standard' => 100_000], [$small], taxed());
    $final = $calc->final(15_000, ['standard' => 100_000], [$small, ...$interim], taxed());

    expect(byCategory($interim))->toBe(['standard' => [30_000, 4_790]])
        ->and(byCategory($final->lines))->toBe(['standard' => [70_000, 11_176]])
        ->and($final->payable())->toBe(15_000);
});

it('C12 credits a final with offset in two steps', function () {
    $calc = new TaxCalculator;
    $invoiced = [new TaxLine(TaxCategory::Standard, 1900, 84_034, 15_966)];
    $first = $calc->credit($invoiced, [], 45_000);
    $second = $calc->credit($invoiced, $first, 55_000);

    expect([$first[0]->vat, $second[0]->vat])->toBe([7_185, 8_781]);
});

it('C13 corrects the down payment when the rate rises', function () {
    $calc = new TaxCalculator;
    $first = $calc->installment(55_000, ['standard' => 100_000], [], taxed());
    $final = $calc->final(45_000, ['standard' => 100_000], $first, taxed(2100));

    expect($first[0]->vat)->toBe(8_782)
        ->and($final->lines[0]->rate)->toBe(2100)
        ->and($final->lines[0]->vat)->toBe(8_573)
        ->and($final->lines[0]->net)->toBe(36_427);
});

it('adjusts the target over the categories for a confirmed deviation', function () use ($basis) {
    $final = (new TaxCalculator)->final(121_000, $basis, [], taxed());

    expect(byCategory($final->lines))->toBe(['standard' => [110_000, 17_563], 'reduced' => [11_000, 720]]);
});

it('C14 and C15 keeps a price with VAT as it is', function () {
    $calc = new TaxCalculator;
    $lines = fn (array $amounts) => array_map(fn (int $a) => ['category' => TaxCategory::Standard, 'amount' => $a], $amounts);

    $one = $calc->price($lines([9_999]), true, taxed());
    $three = $calc->price($lines([3_333, 3_333, 3_333]), true, taxed());
    $net = $calc->price($lines([2_801, 2_801, 2_801]), false, taxed());

    expect([$one->net, $one->vat])->toBe([8_403, 1_596])
        ->and($three->gross())->toBe(9_999)
        ->and($net->gross())->toBe(10_000)
        ->and(array_sum(array_map(fn (TaxLine $l) => $l->vat, $three->positions)))->toBe($three->vat)
        ->and(array_sum(array_map(fn (TaxLine $l) => $l->net, $three->positions)))->toBe($three->net);
});

it('shares a discount over the categories and closes the positions on them', function () {
    $priced = (new TaxCalculator)->price([
        ['category' => TaxCategory::Standard, 'amount' => 100_000],
        ['category' => TaxCategory::Reduced, 'amount' => 10_000],
    ], false, taxed(), 11_000);

    expect(byCategory($priced->lines))->toBe(['standard' => [107_100, 17_100], 'reduced' => [9_630, 630]])
        ->and(byCategory($priced->positions))->toBe(byCategory($priced->lines));
});

it('taxes nothing for a small business and keeps the category', function () {
    $priced = (new TaxCalculator)->price([['category' => TaxCategory::Reduced, 'amount' => 10_000]], false, new TaxContext(false, 1900, 700));

    expect($priced->vat)->toBe(0)
        ->and($priced->gross())->toBe(10_000)
        ->and($priced->lines[0]->category)->toBe(TaxCategory::Reduced)
        ->and($priced->lines[0]->rate)->toBe(0);
});

it('reprices a gross target at the rate that applies', function () {
    $lines = (new TaxCalculator)->reprice(['standard' => 100_000], taxed());

    expect([$lines[0]->net, $lines[0]->vat])->toBe([84_034, 15_966]);
});

it('closes every split on the total without a negative share', function () {
    mt_srand(826);
    $calc = new TaxCalculator;

    for ($run = 0; $run < 2_000; $run++) {
        $target = array_filter(['standard' => mt_rand(0, 200_000), 'reduced' => mt_rand(0, 50_000), 'zero' => mt_rand(0, 3) ? 0 : mt_rand(1, 9_000)]);
        if ($target === []) {
            continue;
        }

        $open = array_sum($target);
        $booked = [];

        while ($open > 0) {
            $amount = mt_rand(0, 2) ? mt_rand(1, $open) : $open;
            $lines = $calc->installment($amount, $target, $booked, taxed());

            expect(array_sum(array_map(fn (TaxLine $l) => $l->gross(), $lines)))->toBe($amount);
            foreach ($lines as $line) {
                expect($line->gross())->toBeGreaterThanOrEqual(0)
                    ->and(abs($line->vat - $calc->vatFromGross($line->gross(), $line->rate)))->toBeLessThanOrEqual(1);
            }

            $booked = [...$booked, ...$lines];
            $open -= $amount;
        }

        foreach ($target as $category => $gross) {
            expect(byCategory($booked)[$category])->toBe([$gross, $calc->vatFromGross($gross, taxed()->rate(TaxCategory::from($category)))]);
        }

        $left = array_sum($target);
        $credited = [];

        while ($left > 0) {
            $amount = mt_rand(0, 2) ? mt_rand(1, $left) : $left;
            $lines = $calc->credit($booked, $credited, $amount);
            foreach ($lines as $line) {
                expect($line->gross())->toBeGreaterThanOrEqual(0);
            }
            $credited = [...$credited, ...$lines];
            $left -= $amount;
        }

        expect(byCategory($credited))->toEqual(byCategory($booked));
    }
});
