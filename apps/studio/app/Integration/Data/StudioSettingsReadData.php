<?php

namespace App\Integration\Data;

use App\Models\StudioSettings;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What create_quote needs to reason about a studio's own defaults, and
 * nothing more — no mail credentials, no bank details, no Stripe keys. See
 * App\Settings\Data\StudioSettingsData for the admin surface's full row.
 */
#[TypeScript]
class StudioSettingsReadData extends Data
{
    public function __construct(
        public string $vatMode,
        public int $vatRate,
        public bool $pricesIncludeVat,
        public int $quoteValidityDays,
        public int $paymentTermDays,
        public int $depositPercentage,
    ) {}

    public static function current(): self
    {
        return new self(
            vatMode: StudioSettings::current()->vat_mode,
            vatRate: TaxRates::at(TaxCategory::Standard, now()),
            pricesIncludeVat: StudioSettings::current()->prices_include_vat,
            quoteValidityDays: StudioSettings::current()->quote_validity_days,
            paymentTermDays: StudioSettings::current()->payment_term_days,
            depositPercentage: StudioSettings::current()->deposit_percentage,
        );
    }
}
