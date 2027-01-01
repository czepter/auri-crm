<?php

namespace App\Tax\Data;

use App\Tax\Enums\TaxCategory;

/** Status and rates of one document. */
final readonly class TaxContext
{
    public function __construct(
        public bool $taxed,
        public int $standard,
        public int $reduced,
    ) {}

    public function rate(TaxCategory $category): int
    {
        if (! $this->taxed) {
            return 0;
        }

        return match ($category) {
            TaxCategory::Standard => $this->standard,
            TaxCategory::Reduced => $this->reduced,
            TaxCategory::Zero => 0,
        };
    }
}
