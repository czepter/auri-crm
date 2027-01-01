<?php

namespace App\Settings\Actions;

use App\Catalog\Models\CatalogItem;
use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Models\StudioSettings;
use App\Models\User;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\PriceMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Catalog and package prices follow the price mode; quotes keep the one they were written in. */
class ChangePriceMode
{
    public function __construct(private readonly UpdateStudioSetting $update) {}

    public function __invoke(bool $included, ?User $actor): void
    {
        DB::transaction(function () use ($included, $actor) {
            $settings = StudioSettings::query()->lockForUpdate()->firstOrFail();

            if ($settings->prices_include_vat === $included) {
                return;
            }

            if ($settings->vat_mode === 'small_business') {
                throw ValidationException::withMessages(['prices_include_vat' => __('payments.smallBusinessPricesAreGross')]);
            }

            foreach ([CatalogItem::query(), PackageItem::query()] as $priced) {
                $priced->whereNotNull('unit_price')->lockForUpdate()->get()->each(
                    fn (CatalogItem|PackageItem $item) => $item->update([
                        'unit_price' => PriceMode::converted((int) $item->unit_price, $item instanceof PackageItem ? $item->taxCategory() : TaxCategory::tryFrom((string) $item->tax_category) ?? TaxCategory::Standard, $included),
                    ])
                );
            }

            Package::query()->whereNotNull('hourly_rate')->lockForUpdate()->get()->each(
                fn (Package $package) => $package->update(['hourly_rate' => PriceMode::converted((int) $package->hourly_rate, TaxCategory::Standard, $included)])
            );

            ($this->update)('prices_include_vat', $included, $actor);
        });
    }
}
