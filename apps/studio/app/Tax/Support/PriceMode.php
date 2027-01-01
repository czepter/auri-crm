<?php

namespace App\Tax\Support;

use App\Models\StudioSettings;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;

/** A price moved between net and end price, at today's rate of its category. */
final class PriceMode
{
    public static function converted(int $price, TaxCategory $category, bool $toIncluded): int
    {
        $rate = TaxContext::for(now())->rate($category);
        $calculator = new TaxCalculator;

        return $toIncluded ? $price + $calculator->vatFromNet($price, $rate) : $price - $calculator->vatFromGross($price, $rate);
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
