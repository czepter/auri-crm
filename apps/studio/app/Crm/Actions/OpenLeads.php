<?php

namespace App\Crm\Actions;

use App\Crm\Data\DateConflictData;
use App\Crm\Data\LeadCardData;
use App\Crm\Data\LeadQueueRowData;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\Lead;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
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

    private const GROUPS = ['unbeantwortet', 'angebot', 'angenommen'];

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
        $action = $this->leads()->filter(fn (Lead $lead) => in_array($this->group($lead->stage), ['unbeantwortet', 'angenommen'], true))->count();
        $waiting = $this->leads()->filter(fn (Lead $lead) => $this->group($lead->stage) === 'angebot')->count();
        $booked = $this->booked()->count();

        return [
            'du_bist_dran' => $action,
            'kunde_ist_dran' => $waiting,
            'gebucht' => $booked,
            'alle' => $action + $waiting + $booked,
        ];
    }

    /** @return list<LeadCardData> */
    public function forTab(string $tab): array
    {
        $byCase = $this->cards()
            ->concat($this->bookedCards())
            ->keyBy(fn (LeadCardData $card) => $card->id);

        $selected = match ($tab) {
            'kunde_ist_dran' => $this->leads()->filter(fn (Lead $lead) => $this->group($lead->stage) === 'angebot'),
            'gebucht' => $this->booked(),
            'alle' => $this->leads()->concat($this->booked()),
            default => $this->leads()->filter(fn (Lead $lead) => in_array($this->group($lead->stage), ['unbeantwortet', 'angenommen'], true)),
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
            $this->group($lead->stage) === 'angenommen' => 'book',
            $this->group($lead->stage) === 'angebot' => 'followUp',
            $lead->case->currentQuote?->status->value === 'draft' => 'sendQuote',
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
                $this->leads()->filter(fn (Lead $lead) => $this->group($lead->stage) === $key)
            )
                ->map($row)
                ->values()
                ->all(),
        ])->values()->all();
    }

    /**
     * Which of the three the stage falls in, read off the anchors rather than
     * a list of stage keys: a studio that inserts "Vorgespräch" before the
     * offer has added an unanswered inquiry, and nothing here should need
     * telling. A stage before the offer anchor is unanswered, one at or past
     * acceptance is accepted, the span between them is the offer.
     */
    private function group(?Stage $stage): string
    {
        // An inquiry no stage claims is still one the badge counts.
        if ($stage === null) {
            return 'unbeantwortet';
        }

        $sent = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteSent)?->sort_order;
        $accepted = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteAccepted)?->sort_order;

        return match (true) {
            $accepted !== null && $stage->sort_order >= $accepted => 'angenommen',
            $sent !== null && $stage->sort_order >= $sent => 'angebot',
            default => 'unbeantwortet',
        };
    }

    /** @return Collection<int, Lead> */
    private function leads(): Collection
    {
        $viewer = $this->viewer ?? auth('staff')->user();

        return $this->leads ??= Lead::query()
            ->open()
            ->unbooked()
            ->when($viewer !== null, fn ($q) => $q->whereHas('case', fn ($case) => $case->visibleTo($viewer)))
            ->with(['case.contacts', 'case.shoots', 'case.primaryShoot', 'case.currentQuote'])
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
