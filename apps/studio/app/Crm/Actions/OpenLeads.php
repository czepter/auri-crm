<?php

namespace App\Crm\Actions;

use App\Crm\Data\DateConflictData;
use App\Crm\Data\LeadCardData;
use App\Crm\Data\LeadQueueRowData;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Lead;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
use App\Engagement\Models\Thread;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Every open inquiry, read once per request, in the three shapes the screens
 * ask for: the cards a board column holds, those cards grouped by working
 * state, and the rows of the queue pane.
 *
 * Working state — unanswered, offer out, accepted — is not the six funnel
 * stages: six stages are the view of the funnel, three groups are the view of
 * the day. The grouping is private, so a screen that wants it asks here
 * instead of rebuilding it beside the pane.
 */
class OpenLeads
{
    public const TABS = ['du_bist_dran', 'kunde_ist_dran', 'gebucht', 'alle'];

    private const GROUPS = ['unbeantwortet', 'wartet', 'angebot', 'angenommen'];

    /** @var Collection<int, Lead>|null */
    private ?Collection $leads = null;

    /** @var Collection<int, Lead>|null */
    private ?Collection $bookedLeads = null;

    /** @var Collection<int, LeadCardData>|null */
    private ?Collection $cards = null;

    /** @var Collection<int, LeadCardData>|null */
    private ?Collection $bookedCards = null;

    /** @var array<string, list<DateConflictData>>|null */
    private ?array $conflicts = null;

    private ?User $viewer = null;

    public function __construct(
        private readonly CheckDateAvailability $availability,
        private readonly CrmVocabulary $stages,
    ) {}

    public function forViewer(?User $viewer): self
    {
        if ($this->viewer?->id !== $viewer?->id) {
            $this->viewer = $viewer;
            $this->leads = null;
            $this->cards = null;
            $this->bookedLeads = null;
            $this->bookedCards = null;
            $this->conflicts = null;
        }

        return $this;
    }

    /** @return Collection<int, LeadCardData> */
    public function cards(): Collection
    {
        return $this->cards ??= $this->toCards($this->leads());
    }

    /** @return array{du_bist_dran: int, kunde_ist_dran: int, gebucht: int, alle: int} */
    public function tabCounts(): array
    {
        $action = $this->leads()->filter(fn (Lead $lead) => in_array($this->group($lead), ['unbeantwortet', 'angenommen'], true))->count();
        $waiting = $this->leads()->filter(fn (Lead $lead) => in_array($this->group($lead), ['wartet', 'angebot'], true))->count();
        $booked = $this->booked()->count();

        return [
            'du_bist_dran' => $action,
            'kunde_ist_dran' => $waiting,
            'gebucht' => $booked,
            'alle' => $action + $waiting + $booked,
        ];
    }

    public function waitingForReplyCount(): int
    {
        return $this->leads()->filter(fn (Lead $lead) => $this->needsStudioReply($lead))->count();
    }

    /** @return list<LeadCardData> */
    public function forTab(string $tab): array
    {
        $byCase = $this->cards()
            ->concat($this->bookedCards())
            ->keyBy(fn (LeadCardData $card) => $card->id);

        $selected = match ($tab) {
            'kunde_ist_dran' => $this->leads()->filter(fn (Lead $lead) => in_array($this->group($lead), ['wartet', 'angebot'], true)),
            'gebucht' => $this->booked(),
            'alle' => $this->leads()->concat($this->booked()),
            default => $this->leads()->filter(fn (Lead $lead) => in_array($this->group($lead), ['unbeantwortet', 'angenommen'], true)),
        };

        return $this->sortByWaitingTime($selected)
            ->map(fn (Lead $lead) => $byCase[$lead->case->public_id])
            ->values()
            ->all();
    }

    /** @return list<array{key: string, rows: list<LeadCardData>}> */
    public function groups(): array
    {
        $byLead = $this->cards()->keyBy(fn (LeadCardData $card) => $card->id);

        return $this->grouped(fn (Lead $lead) => $byLead[$lead->case->public_id]);
    }

    /** @return list<array{key: string, rows: list<LeadQueueRowData>}> */
    public function queue(?Lead $open = null): array
    {
        return $this->grouped(fn (Lead $lead) => LeadQueueRowData::fromLead($lead, $open, $this->step($lead)));
    }

    private function step(Lead $lead): string
    {
        return match (true) {
            $lead->case->primaryShoot?->date === null => 'date',
            $this->group($lead) === 'angenommen' => 'book',
            $this->group($lead) === 'angebot' => 'followUp',
            $lead->case->currentQuote?->status->value === 'draft' => 'sendQuote',
            $this->group($lead) === 'wartet' => 'followUp',
            default => 'reply',
        };
    }

    /** The sidebar's badge, which needs the number and none of the rows. */
    public function count(): int
    {
        $viewer = $this->viewer ?? auth('staff')->user();

        return Lead::query()
            ->open()
            ->unbooked()
            ->when($viewer !== null, fn ($q) => $q->whereHas('case', fn ($case) => $case->visibleTo($viewer)))
            ->count();
    }

    /** @return list<array{key: string, rows: list<mixed>}> */
    private function grouped(callable $row): array
    {
        return collect(self::GROUPS)->map(fn (string $key) => [
            'key' => $key,
            'rows' => $this->sortByWaitingTime(
                $this->leads()->filter(fn (Lead $lead) => $this->group($lead) === $key)
            )
                ->map($row)
                ->values()
                ->all(),
        ])->values()->all();
    }

    /**
     * Whether the studio owes a reply on this open inquiry: never once an
     * offer is out or accepted; otherwise read off the latest visible message
     * when one exists, or the Entry stage anchor when no message exists yet.
     */
    public function needsStudioReply(Lead $lead): bool
    {
        $stage = $lead->stage;

        if ($stage !== null) {
            $sent = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteSent)?->sort_order;
            $accepted = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteAccepted)?->sort_order;

            if (($accepted !== null && $stage->sort_order >= $accepted)
                || ($sent !== null && $stage->sort_order >= $sent)) {
                return false;
            }
        }

        $thread = $this->resolveReplyThread($lead->case);

        if ($thread !== null) {
            $latest = $thread->relationLoaded('latestMessage')
                ? $thread->latestMessage
                : $thread->latestMessage()->first();

            if ($latest !== null) {
                return $latest->contact_id !== null || $latest->delivery_state === 'failed';
            }
        }

        return $stage === null || $stage->anchor === StageAnchor::Entry;
    }

    /**
     * Same deterministic thread choice across /anfragen (eager-loaded) and
     * /anfragen/{case}: newest visible thread with an active non-erased
     * participant, else newest visible thread by id.
     */
    private function resolveReplyThread(ClientCase $case): ?Thread
    {
        if ($case->relationLoaded('threads')) {
            return $case->threads->first(
                fn (Thread $thread) => $thread->relationLoaded('participants') && $thread->participants->isNotEmpty(),
            ) ?? $case->threads->first();
        }

        return $case->visibleActiveThread()
            ?? $case->threads()->visible()->reorder('id', 'desc')->first();
    }

    private function group(Lead $lead): string
    {
        $stage = $lead->stage;

        if ($stage !== null) {
            $sent = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteSent)?->sort_order;
            $accepted = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteAccepted)?->sort_order;

            if ($accepted !== null && $stage->sort_order >= $accepted) {
                return 'angenommen';
            }

            if ($sent !== null && $stage->sort_order >= $sent) {
                return 'angebot';
            }
        }

        return $this->needsStudioReply($lead) ? 'unbeantwortet' : 'wartet';
    }

    /** @return Collection<int, Lead> */
    private function leads(): Collection
    {
        $viewer = $this->viewer ?? auth('staff')->user();

        return $this->leads ??= Lead::query()
            ->open()
            ->unbooked()
            ->when($viewer !== null, fn ($q) => $q->whereHas('case', fn ($case) => $case->visibleTo($viewer)))
            ->with([
                'case.contacts',
                'case.shoots',
                'case.primaryShoot',
                'case.currentQuote',
                'case.threads' => fn ($q) => $q
                    ->visible()
                    ->reorder('id', 'desc')
                    ->with([
                        'latestMessage',
                        'participants' => fn ($p) => $p
                            ->whereNotNull('contact_id')
                            ->active()
                            ->whereHas('contact', fn ($c) => $c->whereNull('dsgvo_erased_at')),
                    ]),
            ])
            ->orderBy('stage_entered_at')
            ->orderBy('captured_at')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Lead> */
    private function booked(): Collection
    {
        $viewer = $this->viewer ?? auth('staff')->user();

        return $this->bookedLeads ??= Lead::query()
            ->open()
            ->whereHas('case', fn ($case) => $case->booked()->when($viewer !== null, fn ($q) => $q->visibleTo($viewer)))
            ->with(['case.contacts', 'case.shoots', 'case.primaryShoot', 'case.currentQuote'])
            ->orderBy('stage_entered_at')
            ->orderBy('captured_at')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, LeadCardData> */
    private function bookedCards(): Collection
    {
        return $this->bookedCards ??= $this->toCards($this->booked());
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @return Collection<int, LeadCardData>
     */
    private function toCards(Collection $leads): Collection
    {
        return $leads->map(function (Lead $lead) {
            $date = $lead->case->primaryShoot?->date?->format('Y-m-d');

            // Every shoot on that date, minus this project's own — the query
            // cannot exclude it, because a different card needs that same row.
            $conflicts = collect($this->conflicts()[$date] ?? [])
                ->reject(fn ($conflict) => $conflict->projectId === $lead->case->public_id)
                ->values()
                ->all();

            return LeadCardData::fromLead($lead, $conflicts);
        })->values();
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @return Collection<int, Lead>
     */
    private function sortByWaitingTime(Collection $leads): Collection
    {
        return $leads->sortBy([
            fn (Lead $a, Lead $b) => ($a->stage_entered_at ?? $a->captured_at)?->getTimestamp() <=> ($b->stage_entered_at ?? $b->captured_at)?->getTimestamp(),
            fn (Lead $a, Lead $b) => $a->captured_at?->getTimestamp() <=> $b->captured_at?->getTimestamp(),
            fn (Lead $a, Lead $b) => $a->id <=> $b->id,
        ])->values();
    }

    /**
     * One conflict query for every date on the screen. Resolving per card is
     * the obvious implementation and is an N+1 nobody notices at eleven cards.
     *
     * @return array<string, list<DateConflictData>>
     */
    private function conflicts(): array
    {
        return $this->conflicts ??= $this->availability->forDates(
            $this->leads()
                ->concat($this->booked())
                ->map(fn (Lead $lead) => $lead->case->primaryShoot?->date?->format('Y-m-d'))
                ->filter()
                ->unique()
                ->values()
                ->all(),
            viewer: $this->viewer ?? auth('staff')->user(),
        );
    }
}
