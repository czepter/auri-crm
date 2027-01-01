<?php

namespace App\Tax\Models\Concerns;

use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;

/** The category belongs to the line; its `vat_rate` follows from it. */
trait HasTaxCategory
{
    public static function bootHasTaxCategory(): void
    {
        static::saving(function (self $line) {
            if ($line->tax_category !== null && $line->isDirty('tax_category')) {
                $line->vat_rate = TaxRates::column($line->tax_category, now());
            }
        });
    }

    public function initializeHasTaxCategory(): void
    {
        $this->mergeFillable(['tax_category']);
        $this->mergeCasts(['tax_category' => TaxCategory::class]);
    }

    /** A line written with a rate alone, as imports and older rows are. */
    public function taxCategory(): TaxCategory
    {
        return $this->tax_category ?? TaxCategory::ofRate($this->vat_rate);
    }
}
