<?php

namespace App\Catalog\Data;

use App\Catalog\Models\PackageItem;
use App\Tax\Support\PriceMode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class PackageItemData extends Data
{
    public function __construct(
        public string $id,
        public string $title,
        public ?string $description,
        public int $quantity,
        public ?int $unitPrice,
        // #412: null heisst der Satz des Angebots, nicht null Prozent.
        public ?int $vatRate = null,
        public ?string $taxCategory = null,
        // Q-09/Q-10: der Baustein-Teil einer Zeile.
        public bool $selectable = false,
        public bool $selected = false,
        public ?string $outcome = null,
        public bool $hasImage = false,
        public ?int $netPrice = null,
        public ?int $endPrice = null,
    ) {}

    public static function fromModel(PackageItem $item): self
    {
        $prices = PriceMode::both($item->unit_price, $item->taxCategory());

        return new self(
            id: $item->public_id,
            title: $item->title,
            description: $item->description,
            quantity: $item->quantity,
            unitPrice: $item->unit_price,
            vatRate: $item->vat_rate,
            taxCategory: $item->taxCategory()->value,
            selectable: $item->selectable,
            selected: $item->selected,
            outcome: $item->outcome,
            // Nur ob es eines gibt. Der Pfad bleibt auf dem Server: das
            // Formular schickt die id zurueck, und der Controller schlaegt
            // den Pfad an der eigenen Zeile nach.
            hasImage: $item->image_path !== null,
            netPrice: $prices['netPrice'],
            endPrice: $prices['endPrice'],
        );
    }
}
