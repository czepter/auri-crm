<?php

namespace App\Tax\Data;

use App\Models\StudioSettings;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;
use Carbon\CarbonInterface;

/** Status and rates of one document. */
final readonly class TaxContext
{
    public function __construct(
        public bool $taxed,
        public int $standard,
        public int $reduced,
    ) {}

    /** The rate follows the date of the service; without a shoot, the date of issue. */
    public static function for(CarbonInterface $issuedOn, ?CarbonInterface $serviceOn = null): self
    {
        $date = $serviceOn ?? $issuedOn;

        return new self(
            StudioSettings::current()->vat_mode !== 'small_business',
            TaxRates::at(TaxCategory::Standard, $date),
            TaxRates::at(TaxCategory::Reduced, $date),
        );
    }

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
