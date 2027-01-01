<?php

namespace App\Quotes\Actions;

use App\Documents\Support\InlineHtmlSanitizer;
use App\Models\StudioSettings;
use App\Models\User;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Events\QuoteRevised;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\AuditLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "A revision is a new row carrying its predecessor's id, and the
 * predecessor becomes superseded in the same transaction as the new row
 * insert" — the issue's own words. A sent quote is never edited back to
 * draft: a client who accepted a specific document is owed that exact
 * document, so a change becomes a second quote instead, and the first stays
 * exactly as it was sent (Quote::booted()'s guard is what makes that hold).
 *
 * Ships unwired: nothing calls this yet. The staff action that triggers a
 * revision — "the client asked for a change to a quote already sent" — has
 * no screen of its own in this story's mockup (04-angebot shows only the
 * post-acceptance state), so wiring a route and a button here would be
 * inventing UI the issue never asked for. Q-07 is the next story that
 * touches this screen and is the natural place to wire it in.
 */
class ReviseQuote
{
    public function __construct(
        private readonly AllocateDocumentNumber $allocate,
    ) {}

    public function __invoke(Quote $predecessor, ?User $actor = null): Quote
    {
        abort_if($predecessor->isImported(), 404);

        if ($predecessor->status !== QuoteStatus::Sent) {
            throw new DomainException("Quote {$predecessor->public_id} is {$predecessor->status->value} and cannot be revised.");
        }

        return DB::transaction(function () use ($predecessor, $actor) {
            $allocation = ($this->allocate)(documentType: DocumentType::Quote);

            // A predecessor already past its own valid_until would hand the
            // revision straight into AcceptQuote's expiry check — give it a
            // fresh one instead of copying a date already in the past.
            $validUntil = $predecessor->valid_until !== null && $predecessor->valid_until->isPast()
                ? now()->addDays(StudioSettings::current()->quote_validity_days)->toDateString()
                : $predecessor->valid_until;

            $revision = $predecessor->case->quotes()->create([
                'predecessor_id' => $predecessor->id,
                'number' => $allocation['number'],
                'valid_until' => $validUntil,
                'pricing_mode' => $predecessor->pricing_mode,
                'intro' => InlineHtmlSanitizer::letter($predecessor->intro),
                'outro' => InlineHtmlSanitizer::letter($predecessor->outro),
                'discount_type' => $predecessor->discount_type,
                'discount_value' => $predecessor->discount_value,
                'discount_hidden' => $predecessor->discount_hidden,
                'hourly_rate' => $predecessor->hourly_rate,
                'min_hours' => $predecessor->min_hours,
                'max_hours' => $predecessor->max_hours,
                'images_per_hour' => $predecessor->images_per_hour,
                'hours' => $predecessor->hours,
                'time_title' => $predecessor->time_title,
                'time_description' => $predecessor->time_description,
                'time_sort_order' => $predecessor->time_sort_order,
                'prices_include_vat' => $predecessor->prices_include_vat,
                'recipient_contact_id' => $predecessor->recipient_contact_id,
                'recipient_street' => $predecessor->recipient_street,
                'recipient_postcode' => $predecessor->recipient_postcode,
                'recipient_city' => $predecessor->recipient_city,
            ]);

            $revision->update(['showcase_paths' => $predecessor->copyShowcasePaths($revision->showcaseDirectory())]);

            $revision->items()->createMany(
                $predecessor->items->map(fn (QuoteItem $item) => [
                    'title' => $item->title,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'sort_order' => $item->sort_order,
                    'discount_type' => $item->discount_type,
                    'discount_value' => $item->discount_value,
                    'vat_rate' => $item->vat_rate,
                    'tax_category' => $item->tax_category,
                    'selectable' => $item->selectable,
                    'selected' => $item->selected,
                    'outcome' => $item->outcome,
                    'image_path' => $item->image_path,
                ])->all()
            );

            $revision->paymentStages()->createMany(
                $predecessor->paymentStages->map(fn ($stage) => $stage->only(['percent', 'label', 'minimum', 'sort_order', 'note', 'due_on']))->all()
            );

            $revision->recalculateTotal();

            // The one write Quote::booted()'s guard still allows on a sent
            // quote: status alone, to superseded.
            $predecessor->update(['status' => QuoteStatus::Superseded]);

            AuditLogger::record(
                event: 'quote.revised',
                actor: $actor,
                context: ['project' => $predecessor->case->public_id, 'predecessor' => $predecessor->public_id, 'number' => $predecessor->number],
                subject: $revision->public_id,
                projectId: $predecessor->case_id,
            );

            // Dispatched last, inside the transaction — see this event's own
            // docblock for why.
            QuoteRevised::dispatch($predecessor, $revision);

            return $revision;
        });
    }
}
