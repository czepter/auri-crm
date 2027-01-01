<?php

namespace App\Catalog\Actions;

use App\Catalog\Enums\PortalPriceMode;
use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Models\StudioSettings;
use App\Tax\Enums\TaxCategory;
use Illuminate\Validation\Rule;

/**
 * The package editor's save, shared by the board (App\Catalog\Http\
 * Controllers\PackageController) and the api surface.
 *
 * Lines are updated in place by public_id: the editor keeps its ids across a
 * save, and a row's picture stays on it.
 */
class SavePackage
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],

            'portal_offered' => ['sometimes', 'boolean'],
            'portal_price_mode' => ['sometimes', Rule::enum(PortalPriceMode::class)],
            'portal_requires_date' => ['sometimes', 'boolean'],
            'project_type_key' => [
                'nullable',
                'required_if_accepted:portal_offered',
                Rule::exists('project_types', 'key')->where('is_active', true),
            ],
            'gallery_preset_id' => ['nullable', 'string', Rule::exists('gallery_presets', 'public_id')],
            'album_limit' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'album_extra_price_cents' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'prices_include_vat' => ['sometimes', 'boolean', StudioSettings::priceModeRule()],
            'items' => ['array'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            // #412: Basispunkte, leer = der Satz des Angebots, auf dem die
            // Zeile landet. Das Paket bringt den Satz mit, statt ihn bei
            // jedem Angebot neu zu verlangen.
            'items.*.vat_rate' => ['prohibited'],
            'items.*.tax_category' => ['nullable', Rule::enum(TaxCategory::class)],
            // Q-09/Q-10: the block half of a line. `id` is how a picture
            // survives a save — never the path itself:
            // a stored path accepted from a form is a read of any file on
            // the disk, this app's invoices included.
            'items.*.id' => ['nullable', 'string'],
            'items.*.selectable' => ['sometimes', 'boolean'],
            'items.*.selected' => ['sometimes', 'boolean'],
            'items.*.outcome' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @param  array<string, mixed>  $validated  checked against rules() */
    public function __invoke(Package $package, array $validated): Package
    {
        if (array_key_exists('gallery_preset_id', $validated)) {
            $package->forGalleryPreset($validated['gallery_preset_id']);
        }

        $package->fill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            ...array_intersect_key($validated, [
                'is_active' => true,
                'portal_offered' => true,
                'portal_price_mode' => true,
                'portal_requires_date' => true,
                'project_type_key' => true,
                'album_limit' => true,
                'album_extra_price_cents' => true,
            ]),
        ])->save();

        $existing = $package->items()->get()->keyBy('public_id');

        // sort_order comes from list position rather than a field someone
        // fills in: the admin screen reorders by moving a row, not by typing
        // a number.
        foreach (collect($validated['items'] ?? [])->values() as $index => $item) {
            $line = $existing->pull($item['id'] ?? '') ?? new PackageItem;
            $line->fill([
                'title' => $item['title'],
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'] ?? null,
                'tax_category' => array_key_exists('tax_category', $item) ? ($item['tax_category'] ?? TaxCategory::Standard) : $line->tax_category,
                'sort_order' => $index,
                'selectable' => $item['selectable'] ?? false,
                'selected' => $item['selected'] ?? false,
                'outcome' => $item['outcome'] ?? null,
            ]);
            $package->items()->save($line);
        }

        // Dateien bleiben liegen: Altbestand teilt sich Pfade mit anderen Zeilen.
        $existing->each->delete();

        return $package;
    }
}
