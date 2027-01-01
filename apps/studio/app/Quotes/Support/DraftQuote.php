<?php

namespace App\Quotes\Support;

use App\Documents\Support\InlineHtmlSanitizer;
use App\Models\StudioSettings;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Models\QuotePaymentStage;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/** The editor's unsaved state as a quote, for the preview sheet and the figures beside it. */
final class DraftQuote
{
    /** @return array<string, mixed> */
    public static function rules(bool $paperRates = false): array
    {
        return [
            ...($paperRates ? ['paper_rate' => ['nullable', 'integer', 'min:0', 'max:10000'], 'paper_gross' => ['nullable', 'integer', 'min:0']] : []),
            'pricing_mode' => ['nullable', Rule::enum(PricingMode::class)],
            'prices_include_vat' => ['sometimes', 'boolean'],
            'valid_until' => ['nullable', 'date'],
            'service_on' => ['nullable', 'date'],
            'recipient_street' => ['nullable', 'string', 'max:255'],
            'recipient_postcode' => ['nullable', 'string', 'max:32'],
            'recipient_city' => ['nullable', 'string', 'max:255'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'outro' => ['nullable', 'string', 'max:20000'],
            'discount_type' => ['nullable', 'in:percentage,amount'],
            'discount_value' => ['nullable', 'integer', 'min:1'],
            'discount_hidden' => ['sometimes', 'boolean'],
            'items' => ['array'],
            'items.*.title' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer'],
            'items.*.discount_type' => ['nullable', 'in:percentage,amount'],
            'items.*.discount_value' => ['nullable', 'integer', 'min:1'],
            'items.*.vat_rate' => $paperRates ? ['nullable', 'integer', 'min:0', 'max:10000'] : ['prohibited'],
            'items.*.id' => ['nullable', 'string', 'max:64'],
            'items.*.group' => ['nullable', 'string', 'max:64'],
            'items.*.tax_category' => ['nullable', Rule::enum(TaxCategory::class)],
            'items.*.selectable' => ['sometimes', 'boolean'],
            'items.*.selected' => ['sometimes', 'boolean'],
            'items.*.outcome' => ['nullable', 'string', 'max:255'],
            'hourly_rate' => ['nullable', 'integer', 'min:1'],
            'min_hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'max_hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'images_per_hour' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'time_title' => ['nullable', 'string', 'max:255'],
            'time_description' => ['nullable', 'string', 'max:255'],
            'time_sort_order' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'stages' => ['array'],
            'stages.*.percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'stages.*.label' => ['nullable', 'string', 'max:255'],
            'stages.*.minimum' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** @param  array<string, mixed>  $validated */
    public static function from(array $validated, ?Quote $context = null): Quote
    {
        $preview = new Quote(['case_id' => $context?->case_id]);
        // Der Name steht am Kontakt, nicht am Formular; die Anschrift kommt
        // aus dem Entwurf, damit das Blatt dem Feld folgt.
        $preview->setRelation('case', $context?->case);
        $preview->setRelation('recipientContact', $context?->recipientContact);
        $preview->fill([
            // A paper rate belongs to an imported document, whose lines are net.
            'prices_include_vat' => ! isset($validated['paper_rate']) && (bool) ($context?->prices_include_vat ?? $validated['prices_include_vat'] ?? StudioSettings::current()->prices_include_vat),
            'pricing_mode' => $validated['pricing_mode'] ?? PricingMode::Classic->value,
            'valid_until' => $validated['valid_until'] ?? null,
            'recipient_street' => $validated['recipient_street'] ?? null,
            'recipient_postcode' => $validated['recipient_postcode'] ?? null,
            'recipient_city' => $validated['recipient_city'] ?? null,
            'intro' => InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            'outro' => InlineHtmlSanitizer::letter($validated['outro'] ?? null),
            'discount_type' => $validated['discount_type'] ?? null,
            'discount_value' => $validated['discount_value'] ?? null,
            'discount_hidden' => $validated['discount_hidden'] ?? false,
            'hourly_rate' => $validated['hourly_rate'] ?? null,
            'min_hours' => $validated['min_hours'] ?? null,
            'max_hours' => $validated['max_hours'] ?? null,
            'images_per_hour' => $validated['images_per_hour'] ?? null,
            'hours' => $validated['hours'] ?? null,
            'time_title' => $validated['time_title'] ?? null,
            'time_description' => $validated['time_description'] ?? null,
            'time_sort_order' => $validated['time_sort_order'] ?? 0,
        ]);

        $serviceOn = CarbonImmutable::parse($validated['service_on'] ?? now());
        $columns = [];
        $column = function (?string $category) use (&$columns, $serviceOn): ?int {
            return $columns[$category ?? ''] ??= TaxRates::column(TaxCategory::tryFrom($category ?? ''), $serviceOn);
        };

        $items = collect($validated['items'] ?? [])->values()->map(function (array $item, int $index) use ($validated, $column) {
            $quoteItem = new QuoteItem([
                'title' => $item['title'] ?? '',
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => $item['unit_price'] ?? null,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? null,
                'tax_category' => $item['tax_category'] ?? null,
                'vat_rate' => $item['vat_rate'] ?? $validated['paper_rate'] ?? $column($item['tax_category'] ?? null),
                'selectable' => $item['selectable'] ?? false,
                'selected' => $item['selected'] ?? false,
                'outcome' => $item['outcome'] ?? null,
            ]);
            $quoteItem->discount_amount = $quoteItem->resolveDiscountAmount();
            // A stand-in key: the choice is matched by it before the row exists.
            $quoteItem->forceFill(['id' => $index + 1, 'public_id' => $item['id'] ?? "draft-{$index}", 'group' => $item['group'] ?? null]);

            return $quoteItem;
        });
        $preview->setRelation('items', $items);

        $preview->setRelation('paymentStages', collect($validated['stages'] ?? [])->values()->map(fn (array $stage, int $index) => (new QuotePaymentStage([
            'percent' => $stage['percent'] ?? 0,
            'label' => $stage['label'] ?? '',
            'minimum' => $stage['minimum'] ?? 0,
        ]))->forceFill(['public_id' => "draft-{$index}"])));
        $preview->setRelation('predecessor', null);
        $preview->forceFill(['public_id' => 'preview', 'is_addendum' => false]);

        $preview->fill(Quote::computeTotals($items, $preview->discount_type, $preview->discount_value));
        if ($preview->hasSlider()) {
            $preview->net = QuoteRange::preselected($preview);
        }

        if ($preview->prices_include_vat) {
            $preview->net -= Quote::computeVat($preview->net, $items, $preview->vatTime(), true)['vat_amount'];
        }

        return $preview;
    }
}
