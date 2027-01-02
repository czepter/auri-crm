<?php

namespace App\Quotes\Actions;

use App\Documents\Support\InlineHtmlSanitizer;
use App\Models\StudioSettings;
use App\Models\User;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * A new, independent draft carrying another quote's positions and terms —
 * never its history. status, sent_at/sent_channel, predecessor, vat snapshot
 * and accepted_* stay behind: this is a starting point for a new offer, not
 * a clone of one already sent.
 */
class DuplicateQuote
{
    public function __construct(
        private readonly AllocateDocumentNumber $allocate,
    ) {}

    public function __invoke(Quote $source, ?User $actor = null): Quote
    {
        abort_if($source->isImported(), 404);

        $source->loadMissing(['items', 'paymentStages']);

        $copy = DB::transaction(function () use ($source) {
            $allocation = ($this->allocate)(documentType: DocumentType::Quote);

            $quote = $source->case->quotes()->create([
                'pricing_mode' => $source->pricing_mode,
                'number' => $allocation['number'],
                'valid_until' => now()->addDays(StudioSettings::current()->quote_validity_days)->toDateString(),
                'intro' => InlineHtmlSanitizer::letter($source->intro),
                'outro' => InlineHtmlSanitizer::letter($source->outro),
                'discount_type' => $source->discount_type,
                'discount_value' => $source->discount_value,
                'discount_hidden' => $source->discount_hidden,
                'hourly_rate' => $source->hourly_rate,
                'min_hours' => $source->min_hours,
                'max_hours' => $source->max_hours,
                'images_per_hour' => $source->images_per_hour,
                'hours' => $source->hours,
                'time_title' => $source->time_title,
                'time_description' => $source->time_description,
                'time_sort_order' => $source->time_sort_order,
                'prices_include_vat' => $source->prices_include_vat,
                'recipient_contact_id' => $source->recipient_contact_id,
                'recipient_street' => $source->recipient_street,
                'recipient_postcode' => $source->recipient_postcode,
                'recipient_city' => $source->recipient_city,
            ]);

            $quote->update(['showcase_paths' => $source->copyShowcasePaths($quote->showcaseDirectory())]);

            $quote->items()->createMany(
                $source->items->map(fn ($item) => $item->only([
                    'title', 'description', 'quantity', 'unit_price', 'sort_order',
                    'discount_type', 'discount_value', 'vat_rate', 'tax_category', 'selectable', 'selected', 'outcome', 'image_path',
                ]))->all()
            );

            $quote->paymentStages()->createMany(
                $source->paymentStages->map(fn ($stage) => $stage->only(['percent', 'label', 'minimum', 'sort_order', 'note', 'due_on']))->all()
            );

            $quote->recalculateTotal();

            return $quote;
        });

        AuditLogger::record(
            event: 'quote.duplicated',
            actor: $actor,
            context: ['from' => $source->public_id],
            subject: $copy->public_id,
            projectId: $source->case_id,
        );

        return $copy;
    }
}
