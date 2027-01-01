<?php

namespace App\Catalog\Data;

use App\Catalog\Models\PackageItem;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxCalculator;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Eine Zeile, wie ein Bestandskunde sie liest: was sie zusätzlich kostet, nur
 * wenn sie wählbar ist und (noch) nicht vorausgewählt — eine enthaltene oder
 * vorausgewählte Position steckt schon in PortalServiceData::$price, ein
 * zweiter Preis daneben wäre dieselbe Zahl zweimal.
 */
#[TypeScript]
class PortalServiceItemData extends Data
{
    public function __construct(
        public string $title,
        public ?string $description,
        public bool $selectable,
        public bool $selected,
        /** Nur bei einer wählbaren, nicht vorausgewählten Zeile — siehe oben. */
        public ?int $addOnPrice,
    ) {}

    public static function fromModel(PackageItem $item): self
    {
        return new self(
            title: $item->title,
            description: $item->description,
            selectable: $item->selectable,
            selected: $item->selected,
            // Brutto: der Kunde rechnet nicht nach.
            addOnPrice: $item->selectable && ! $item->selected ? self::gross((int) $item->unit_price * $item->quantity) : null,
        );
    }

    private static function gross(int $net): int
    {
        return $net + (new TaxCalculator)->vatFromNet($net, TaxContext::for(now())->rate(TaxCategory::Standard));
    }
}
