<?php

namespace App\Tax\Support;

use App\Models\StudioSettings;
use App\Tax\Enums\TaxCategory;
use Carbon\CarbonImmutable;

/** A price moved between net and end price, at today's rate of its category. */
final class PriceMode
{
    public static function converted(int $price, TaxCategory $category, bool $toIncluded): int
    {
        $rate = self::todaysRate($category);
        $calculator = new TaxCalculator;

        return $toIncluded ? $price + $calculator->vatFromNet($price, $rate) : $price - $calculator->vatFromGross($price, $rate);
    }

    /** Looked up once per request: a catalog list converts every price it shows. */
    private static function todaysRate(TaxCategory $category): int
    {
        $settings = StudioSettings::current();

        if (! $settings->taxedOn(now())) {
            return 0;
        }

        // The captured key is what once() tells the entries apart by.
        $key = [config('tenancy.tenant_id'), $settings->vat_rate, now()->toDateString(), $category];

        return once(fn () => TaxRates::at($key[3], CarbonImmutable::parse($key[2])));
    }

    /** @return array{netPrice: ?int, endPrice: ?int} a shelf price for a document in either unit */
    public static function both(?int $price, TaxCategory $category): array
    {
        $included = StudioSettings::current()->prices_include_vat;
        $other = $price === null ? null : self::converted($price, $category, ! $included);

        return $included ? ['netPrice' => $other, 'endPrice' => $price] : ['netPrice' => $price, 'endPrice' => $other];
    }

    /** What the client pays for a shelf price. */
    public static function endPrice(int $price, TaxCategory $category): int
    {
        return StudioSettings::current()->prices_include_vat ? $price : self::converted($price, $category, true);
    }

    /** A price leaving one document for the studio's shelf, in the shelf's unit. */
    public static function shelved(?int $price, bool $included, TaxCategory $category): ?int
    {
        $studio = StudioSettings::current()->prices_include_vat;

        return $price === null || $included === $studio ? $price : self::converted($price, $category, $studio);
    }
}
