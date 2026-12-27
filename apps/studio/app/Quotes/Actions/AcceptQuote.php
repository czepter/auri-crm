<?php

namespace App\Quotes\Actions;

use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Actions\NotifyStudio;
use App\Crm\Enums\StageAnchor;
use App\Crm\Models\Contact;
use App\Enums\WorkflowEventType;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteAcceptance;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Notifications\QuoteAcceptanceConfirmation;
use App\Quotes\Notifications\Studio\QuoteAccepted;
use App\Quotes\Support\QuoteRange;
use App\Quotes\Support\VatLines;
use App\Support\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The client's own state change, mirrored in shape off Q-06's SendQuote but
 * triggered by the acting contact rather than staff. The whole point of this
 * story: the re-check below runs against the row as it stands right now, at
 * submit — never against whatever a screen rendered minutes or tabs ago. A
 * quote superseded by a revision, or past its own valid_until, is rejected
 * here even when an earlier GET on the same quote had nothing to object to.
 *
 * Idempotent: a doubled request (a retried POST, two tabs) finds the
 * quote already accepted and returns it, rather than failing on the
 * booted() guard's second write or writing a second acceptance.
 *
 * Q-12 gives it a second job. A quote the client may choose from is a
 * configuration until somebody accepts it; this is where the client's choice
 * is written down and where it stops being a range and becomes an amount.
 * What the frontend sends is a proposal — hours outside the range, or a line
 * the studio never made switchable, are refused here rather than quietly
 * bent into shape. The same stance EnsurePortalCapability already takes on
 * the accept_quotes switch.
 */
class AcceptQuote
{
    /** The columns a configurable quote's acceptance may overwrite. */
    public const CONFIGURED = ['hours', 'total', 'discount_amount', 'net', 'vat_amount'];

    public function __construct(
        private readonly NotifyStudio $notifyStudio,
        private readonly AdvanceLeadStage $leads,
        private readonly NotificationService $notifications,
        private readonly RenderQuotePdf $pdf,
    ) {}

    /**
     * @param  ?list<string>  $selectedItemIds  public_ids of the blocks the client switched on; null keeps the studio's preselection
     * @param  ?string  $ip  null when staff record a yes given by mail or phone
     * @param  ?CarbonInterface  $at  when the yes was given, for one entered after the fact
     * @param  ?string  $signature  the name the client typed; null for a yes recorded by staff or the API
     * @param  string  $via  deep_link | sign_in | share_link | staff | api
     * @param  ?User  $actor  the staff user who recorded the yes; null for the client's own
     */
    public function __invoke(
        Quote $quote,
        Contact $contact,
        ?string $ip,
        ?int $hours = null,
        ?array $selectedItemIds = null,
        ?CarbonInterface $at = null,
        ?string $signature = null,
        ?string $userAgent = null,
        string $via = 'staff',
        ?User $actor = null,
    ): Quote {
        abort_if($quote->isImported(), 404);

        [$transitioned, $accepted] = DB::transaction(function () use ($quote, $contact, $ip, $hours, $selectedItemIds, $at, $signature, $userAgent, $via, $actor) {
            $locked = Quote::query()
                ->with(['items', 'case.lead', 'predecessor'])
                ->whereKey($quote->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if($locked->isImported(), 404);

            if ($locked->status === QuoteStatus::Accepted) {
                return [false, $locked];
            }

            if ($locked->status === QuoteStatus::Superseded) {
                throw ValidationException::withMessages(['quote' => __('portal.quote_superseded')]);
            }

            $expired = $locked->valid_until !== null && $locked->valid_until->copy()->endOfDay()->lt($at ?? now());

            if ($locked->status !== QuoteStatus::Sent || $expired) {
                throw ValidationException::withMessages(['quote' => __('portal.quote_not_valid')]);
            }

            // What RevokeStudioAcceptance puts back; read before configuration() flips `selected`.
            $before = $via === 'staff' ? ['before' => [
                ...$locked->only(self::CONFIGURED),
                'selected' => $locked->items->where('selectable', true)->pluck('selected', 'public_id')->all(),
            ]] : [];

            $configuration = $locked->isConfigurable()
                ? $this->configuration($locked, $hours, $selectedItemIds)
                : [];

            $acceptedAt = $at ?? now();
            $snapshot = $locked->pdf_snapshot === null ? ['pdf_snapshot' => $this->pdf->snapshot($locked)] : [];

            $locked->update([
                'status' => QuoteStatus::Accepted,
                'accepted_at' => $acceptedAt,
                'accepted_ip' => $ip,
                'accepted_by_contact_id' => $contact->id,
                ...$configuration['quote'] ?? [],
                ...$snapshot,
            ]);

            QuoteAcceptance::create([
                'quote_id' => $locked->id,
                'contact_id' => $contact->id,
                'accepted_at' => $acceptedAt,
                'ip' => $ip,
                'user_agent' => $userAgent === null ? null : Str::limit($userAgent, 512, ''),
                'signature_name' => $signature,
                'quote_number' => (string) $locked->number,
                'revision' => $this->revision($locked),
                'via' => $via,
            ]);

            // Written after the quote, inside the same transaction: what the
            // client switched on is part of the acceptance, not a separate
            // edit that could survive a rolled-back one.
            foreach ($configuration['selected'] ?? [] as $itemId => $selected) {
                QuoteItem::query()->whereKey($itemId)->update(['selected' => $selected]);
            }

            // actor is the studio's person or null, never $contact — AuditLog::actor_id
            // is a foreign key to staff users, and a Contact is never one.
            AuditLogger::record(
                event: 'quote.accepted',
                actor: $actor,
                context: ['project' => $locked->case->public_id, 'contact' => $contact->public_id, 'number' => $locked->number, 'via' => $via, ...$before],
                subject: $locked->public_id,
                projectId: $locked->case_id,
                occurredAt: $at,
            );

            $this->leads->reach($locked->case->lead, StageAnchor::QuoteAccepted, at: $at);

            WorkflowEvent::record(WorkflowEventType::QuoteAccepted, $locked->case_id, ['quote' => $locked->public_id]);

            return [true, $locked];
        });

        if (! $transitioned) {
            return $accepted;
        }

        $accepted = $accepted->fresh();

        // After commit, a caller's outer transaction included: a mail that has
        // already left cannot be rolled back. The early returns above never
        // reach here, so a doubled request announces the acceptance once.
        DB::afterCommit(function () use ($accepted, $contact, $via) {
            ($this->notifyStudio)(new QuoteAccepted($accepted));

            // Only a yes the client typed themselves: staff and the API record
            // one the client gave elsewhere, and writing back would be noise.
            if (in_array($via, ['deep_link', 'sign_in', 'share_link'], true) && filled($contact->email)) {
                $this->notifications->send($contact, new QuoteAcceptanceConfirmation($accepted));
            }
        });

        return $accepted;
    }

    /** The gross AcceptQuoteByStudio freezes: the studio's preselection. */
    public function previewGross(Quote $quote): int
    {
        // A fresh copy: configuration() writes `selected` onto the loaded items.
        $preview = $quote->fresh();

        if ($preview->isConfigurable()) {
            $preview->forceFill($this->configuration($preview, null, null)['quote']);
        }

        return $preview->gross();
    }

    private function revision(Quote $quote): int
    {
        $revision = 1;

        for ($previous = $quote->predecessor; $previous !== null; $previous = $previous->predecessor) {
            $revision++;
        }

        return $revision;
    }

    /**
     * Q-12: the client's proposal, checked and turned into the columns the
     * acceptance writes.
     *
     * @param  ?list<string>  $selectedItemIds
     * @return array{quote: array<string, mixed>, selected: array<int, bool>}
     */
    private function configuration(Quote $quote, ?int $hours, ?array $selectedItemIds): array
    {
        $timed = $quote->hasSlider();
        $hours = $timed ? $hours ?? $quote->hours ?? $quote->min_hours ?? 0 : null;

        if (
            $timed && (($quote->min_hours !== null && $hours < $quote->min_hours)
            || ($quote->max_hours !== null && $hours > $quote->max_hours))
        ) {
            throw ValidationException::withMessages(['hours' => __('portal.quote_hours_out_of_range')]);
        }

        $selectable = QuoteRange::selectable($quote);
        $selectedItemIds ??= $selectable->where('selected', true)->pluck('public_id')->all();
        $chosen = $selectable->whereIn('public_id', $selectedItemIds);

        // A line the studio never made switchable cannot be switched. Sent
        // as a set difference rather than per line: naming which one was
        // refused would tell a caller what to send next time.
        if ($chosen->count() !== count(array_unique($selectedItemIds))) {
            throw ValidationException::withMessages(['items' => __('portal.quote_item_not_selectable')]);
        }

        $total = QuoteRange::subtotalFor($quote, $hours ?? 0, $chosen->pluck('id'));
        $net = QuoteRange::totalFor($quote, $hours ?? 0, $chosen->pluck('id'));

        // VatLines weighs only charged lines, so it has to see the client's choice, not the preselection.
        // A block, not an arrow function: each() stops at the first callback that returns false.
        $selectable->each(function (QuoteItem $item) use ($chosen): void {
            $item->selected = $chosen->contains('id', $item->id);
        });

        return [
            'quote' => [
                'hours' => $hours,
                'total' => $total,
                'discount_amount' => $total - $net,
                'net' => $net,
                // At the rate frozen at send, never today's setting.
                'vat_amount' => $quote->vat_mode === 'small_business'
                    ? 0
                    : collect(VatLines::fromItems($quote->items, (int) $quote->vat_rate, $net, $quote->vatTime($hours)))->sum('vat'),
            ],
            'selected' => $selectable
                ->mapWithKeys(fn (QuoteItem $item) => [$item->id => $item->selected])
                ->all(),
        ];
    }
}
