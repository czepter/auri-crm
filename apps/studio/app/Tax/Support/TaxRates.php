<?php

namespace App\Tax\Support;

use App\Models\StudioSettings;
use App\Tax\Enums\TaxCategory;
use App\Tax\Models\TaxRate;
use Carbon\CarbonInterface;

final class TaxRates
{
    private const REDUCED = 700;

    public static function at(TaxCategory $category, CarbonInterface $date): int
    {
        if ($category === TaxCategory::Zero) {
            return 0;
        }

        return self::scheduled($category, $date)
            ?? ($category === TaxCategory::Reduced ? self::REDUCED : StudioSettings::current()->vat_rate);
    }

    public static function scheduled(TaxCategory $category, CarbonInterface $date): ?int
    {
        return TaxRate::query()
            ->where('category', $category)
            ->whereDate('valid_from', '<=', $date->toDateString())
            ->latest('valid_from')
            ->value('rate');
    }

    /**
     * The `vat_rate` a line stores beside its category: null is the document's
     * own standard rate, and a § 19 studio puts no rate on a line at all.
     */
    public static function column(?TaxCategory $category, CarbonInterface $date): ?int
    {
        return match (true) {
            $category === null, $category === TaxCategory::Standard => null,
            $category === TaxCategory::Zero => 0,
            StudioSettings::current()->vat_mode === 'small_business' => null,
            default => self::at($category, $date),
        };
    }
}
