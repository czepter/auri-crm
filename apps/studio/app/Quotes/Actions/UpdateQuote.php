<?php

namespace App\Quotes\Actions;

use App\Catalog\Models\PackageItem;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Tax\Enums\TaxCategory;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The draft editor's save, shared by the board (App\Quotes\Http\Controllers\
 * QuoteController) and the api surface.
 *
 * Lines are updated in place by public_id, as SavePackage does: the editor
 * keeps its ids across a save.
 */
class UpdateQuote
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'valid_until' => ['nullable', 'date'],
            // Der Editor schickt den Modus immer; die api-Oberflaeche kennt
            // ihn nicht und laesst das Angebot dann, wie es steht.
            'pricing_mode' => ['sometimes', Rule::enum(PricingMode::class)],
            'recipient_contact' => ['nullable', 'string'],
            'recipient_street' => ['nullable', 'string', 'max:255'],
            'recipient_postcode' => ['nullable', 'string', 'max:32'],
            'recipient_city' => ['nullable', 'string', 'max:255'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'outro' => ['nullable', 'string', 'max:20000'],
            'discount_type' => ['nullable', 'in:percentage,amount', 'required_with:discount_value'],
            'discount_value' => ['nullable', 'integer', 'min:1', 'required_with:discount_type'],
            'discount_hidden' => ['sometimes', 'boolean'],
            'items' => ['array'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer'],
            'items.*.discount_type' => ['nullable', 'in:percentage,amount', 'required_with:items.*.discount_value'],
            'items.*.discount_value' => ['nullable', 'integer', 'min:1', 'required_with:items.*.discount_type'],
            // #412: Basispunkte, leer = der Satz des Angebots. 0 waere ein
            // eigener Satz von null Prozent und ist etwas anderes.
            'items.*.vat_rate' => ['prohibited'],
            'prices_include_vat' => ['sometimes', 'boolean'],
            'items.*.tax_category' => ['nullable', Rule::enum(TaxCategory::class)],
            // Q-08/Q-09/Q-11: der Reglerteil, optional, damit ein Entwurf ohne Stundensatz speichert.
            'hourly_rate' => ['nullable', 'integer', 'min:1'],
            'min_hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'max_hours' => ['nullable', 'integer', 'min:1', 'max:2000', 'gte:min_hours'],
            'images_per_hour' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:2000', 'gte:min_hours', 'lte:max_hours'],
            'time_title' => ['nullable', 'string', 'max:255'],
            'time_description' => ['nullable', 'string', 'max:255'],
            // Wo die Zeitzeile zwischen den Positionen steht, 0 = vor der ersten.
            'time_sort_order' => ['nullable', 'integer', 'min:0', 'max:2000'],
            // `id`, nie der Pfad: das Portal liefert dieses Bild an den
            // Kunden aus, und ein aus einem Formular uebernommener Pfad
            // waere das Lesen jeder Datei auf dem Disk — die Vertraege
            // eingeschlossen.
            'items.*.id' => ['nullable', 'string'],
            // Aus einem Paket uebernommene Zeile: das Bild wird hier nachgeschlagen.
            'items.*.package_item_id' => ['nullable', 'string'],
            'items.*.selectable' => ['sometimes', 'boolean'],
            'items.*.selected' => ['sometimes', 'boolean'],
            'items.*.outcome' => ['nullable', 'string', 'max:255'],
            'stages' => ['array'],
            'stages.*.percent' => ['required', 'integer', 'min:0', 'max:100'],
            'stages.*.label' => ['required', 'string', 'max:255'],
            'stages.*.minimum' => ['nullable', 'integer', 'min:0'],
            'stages.*.note' => ['nullable', 'string', 'max:255'],
            'stages.*.due_on' => ['nullable', 'date'],
        ];
    }

    /** @param  array<string, mixed>  $validated  checked against rules() */
    public function __invoke(Quote $quote, array $validated): void
    {
        abort_if($quote->isImported(), 404);

        if (isset($validated['prices_include_vat']) && (bool) $validated['prices_include_vat'] !== (bool) $quote->prices_include_vat) {
            throw ValidationException::withMessages(['prices_include_vat' => __('payments.priceModeChanged')]);
        }

        $recipientFields = [];

        if (array_key_exists('recipient_contact', $validated)) {
            $recipient = ! empty($validated['recipient_contact'])
                ? $quote->case->contacts()->where('contacts.public_id', $validated['recipient_contact'])->first()
                : null;

            if ($recipient !== null && blank($recipient->street) && blank($recipient->postcode) && blank($recipient->city)) {
                $recipient->update([
                    'street' => $validated['recipient_street'] ?? null,
                    'postcode' => $validated['recipient_postcode'] ?? null,
                    'city' => $validated['recipient_city'] ?? null,
                ]);
            }

            $recipientFields = [
                // Ein vom Projekt geloester Kontakt findet sich hier nicht
                // mehr — den Empfaenger des Angebots kostet das nichts.
                'recipient_contact_id' => empty($validated['recipient_contact'])
                    ? null
                    : ($recipient?->id ?? $quote->recipient_contact_id),
                'recipient_street' => $validated['recipient_street'] ?? null,
                'recipient_postcode' => $validated['recipient_postcode'] ?? null,
                'recipient_city' => $validated['recipient_city'] ?? null,
            ];
        }

        // §4.1: der Modus ist der Schalter, nicht der Stundensatz. Bleibt ein
        // Satz am klassischen Angebot stehen, rendern PDF, Vorschau und Portal
        // einen Regler, den der Editor nicht zeigt. Geleert wird nur auf
        // ausdrueckliche Ansage — ein Aufrufer ohne Modus aendert keinen.
        $mode = $validated['pricing_mode'] ?? $quote->pricing_mode->value;

        $slider = array_key_exists('pricing_mode', $validated) && $mode === PricingMode::Classic->value
            ? array_fill_keys(['hourly_rate', 'min_hours', 'max_hours', 'images_per_hour', 'hours'], null)
            : [
                'hourly_rate' => $validated['hourly_rate'] ?? null,
                'min_hours' => $validated['min_hours'] ?? null,
                'max_hours' => $validated['max_hours'] ?? null,
                'images_per_hour' => $validated['images_per_hour'] ?? null,
                'hours' => $validated['hours'] ?? null,
            ];

        // Verrechnungen sind negative Zeilen; quotes_net_check wuerde einen negativen Endbetrag als 500 ablehnen.
        $items = collect($validated['items'] ?? [])->map(function (array $item) {
            $line = new QuoteItem(Arr::only($item, ['quantity', 'unit_price', 'discount_type', 'discount_value', 'selectable', 'selected']));
            $line->discount_amount = $line->resolveDiscountAmount();

            return $line;
        });

        $time = ($slider['hours'] ?? $slider['min_hours'] ?? 0) * ($slider['hourly_rate'] ?? 0);

        if (Quote::computeTotals($items, null, null)['net'] + $time < 0) {
            throw ValidationException::withMessages(['items' => __('quotes.negativeNet')]);
        }

        $quote->update([
            'valid_until' => $validated['valid_until'] ?? null,
            'pricing_mode' => $mode,
            ...$recipientFields,
            'intro' => InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            'outro' => InlineHtmlSanitizer::letter($validated['outro'] ?? null),
            'discount_type' => $validated['discount_type'] ?? null,
            'discount_value' => $validated['discount_value'] ?? null,
            'discount_hidden' => $validated['discount_hidden'] ?? $quote->discount_hidden,
            ...$slider,
            'time_title' => $validated['time_title'] ?? null,
            'time_description' => $validated['time_description'] ?? null,
            'time_sort_order' => $validated['time_sort_order'] ?? $quote->time_sort_order,
        ]);

        $existing = $quote->items()->get()->keyBy('public_id');

        foreach (collect($validated['items'] ?? [])->values() as $index => $item) {
            $line = $existing->pull($item['id'] ?? '') ?? new QuoteItem;
            $line->fill([
                'title' => $item['title'],
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'] ?? null,
                'sort_order' => $index,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? null,
                'tax_category' => array_key_exists('tax_category', $item) ? ($item['tax_category'] ?? TaxCategory::Standard) : $line->tax_category,
                'selectable' => $item['selectable'] ?? false,
                'selected' => $item['selected'] ?? false,
                'outcome' => $item['outcome'] ?? null,
            ]);
            $line->image_path ??= $this->packageImage($item['package_item_id'] ?? null);
            $quote->items()->save($line);
        }

        $existing->each->delete();

        // Q-11: vollstaendige Ersetzung. Nichts haelt einen Fremdschluessel
        // auf eine Stufe.
        $quote->paymentStages()->delete();
        $quote->paymentStages()->createMany(
            collect($validated['stages'] ?? [])
                ->values()
                ->map(fn (array $stage, int $index) => [
                    'percent' => $stage['percent'],
                    'label' => $stage['label'],
                    'minimum' => $stage['minimum'] ?? 0,
                    'note' => $stage['note'] ?? null,
                    'due_on' => $stage['due_on'] ?? null,
                    'sort_order' => $index,
                ])
                ->all()
        );

        $quote->recalculateTotal();
    }

    private function packageImage(?string $packageItemId): ?string
    {
        return $packageItemId === null
            ? null
            : PackageItem::query()->where('public_id', $packageItemId)->first()?->copyImage();
    }
}
