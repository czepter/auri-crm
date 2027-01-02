<?php

namespace App\Catalog\Data;

use App\Catalog\Enums\PortalPriceMode;
use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Tax\Support\PriceMode;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Ein Paket, wie ein Bestandskunde es sieht. Nicht PackageData: das trägt
 * Positionspreise und den Aktiv-Schalter, also die Kalkulation und die
 * Verwaltung. Ein Kunde wählt eine Leistung danach, was drinsteckt und was
 * sie kostet — die eine Zahl, nicht ihre Herleitung.
 */
#[TypeScript]
class PortalServiceData extends Data
{
    /** @param list<PortalServiceItemData> $items */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $description,
        public ?int $price,
        public string $priceMode,
        public bool $requiresDate,
        public bool $hasImage,
        public array $items,
    ) {}

    /** @return Collection<int, PackageItem> */
    public static function charged(Package $package): Collection
    {
        return $package->items->filter(fn (PackageItem $item) => ! $item->selectable || $item->selected);
    }

    public static function fromModel(Package $package): self
    {
        $mode = $package->portal_price_mode ?? PortalPriceMode::Exact;

        return new self(
            id: $package->public_id,
            name: $package->name,
            description: $package->description,
            // Auf Anfrage heißt: es steht keine Zahl da. Eine mitgelieferte,
            // die das Frontend verstecken soll, stünde im Netzwerk-Tab.
            //
            // Eine wählbare Position zählt nur mit, wenn sie schon
            // vorausgewählt ist — sonst wäre sie im Preis drin, bevor der
            // Kunde sie überhaupt gewählt hat (Q-09's Wahlmodus zieht dieselbe
            // Grenze: chargedRows filtert genauso).
            // Endpreis, einmal je Satzart gerechnet.
            price: $mode === PortalPriceMode::OnRequest ? null : (int) self::charged($package)
                ->groupBy(fn (PackageItem $item) => $item->taxCategory()->value)
                ->sum(fn (Collection $items) => PriceMode::endPrice(
                    (int) $items->sum(fn (PackageItem $item) => (int) $item->unit_price * $item->quantity),
                    $items->first()->taxCategory(),
                )),
            priceMode: $mode->value,
            requiresDate: $package->portal_requires_date,
            hasImage: $package->portal_image_path !== null,
            items: $package->items->map(PortalServiceItemData::fromModel(...))->all(),
        );
    }
}
