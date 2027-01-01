<?php

namespace App\Catalog\Data;

use App\Catalog\Models\CatalogItem;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\PriceMode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class CatalogItemData extends Data
{
    public function __construct(
        public string $id,
        public string $title,
        public ?string $description,
        public ?int $unitPrice,
        public string $taxCategory,
        // The price for a document written without and with VAT.
        public ?int $netPrice = null,
        public ?int $endPrice = null,
    ) {}

    public static function fromModel(CatalogItem $item): self
    {
        $prices = PriceMode::both($item->unit_price, TaxCategory::tryFrom((string) $item->tax_category) ?? TaxCategory::Standard);

        return new self(
            id: $item->public_id,
            title: $item->title,
            description: $item->description,
            unitPrice: $item->unit_price,
            taxCategory: $item->tax_category ?? 'standard',
            netPrice: $prices['netPrice'],
            endPrice: $prices['endPrice'],
        );
    }
}
