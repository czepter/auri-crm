<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowConditions;
use App\Crm\Models\ClientCase;
use App\Crm\Models\RecurringDate;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * AURIC-150: gives every stored yearly date a run for its next occurrence,
 * once per published yearly workflow. A case without the date starts
 * nothing. The dedupe key holds the occurrence, so a daily pass starts each
 * year's run once and the next one only after this year's date has passed.
 */
class StartYearlyWorkflows
{
    public function __construct(
        private readonly AdvanceWorkflowRun $advance,
        private readonly WorkflowConditions $conditions,
        private readonly WorkflowAnchors $anchors,
    ) {}

    public function __invoke(?ClientCase $only = null): int
    {
        $today = CarbonImmutable::now(StudioSettings::current()->localTimezone())->startOfDay();
        $started = 0;

        $versions = WorkflowVersion::query()
            ->where('status', WorkflowVersionStatus::Published)
            ->whereRaw("graph->'nodes' @> ?::jsonb", [json_encode([['type' => 'trigger', 'params' => ['kind' => 'yearly']]])])
            ->whereHas('definition', fn ($query) => $query->where('mode', '!=', WorkflowMode::Off)->whereNull('stopped_at'))
            ->orderByDesc('version')
            ->get()
            ->unique('workflow_definition_id');

        foreach ($versions as $version) {
            $node = collect($version->graph['nodes'])->firstWhere('type', 'trigger');

            foreach ($this->dates($node['params']['anchor'], $only) as [$case, $start, $recurring]) {
                if ($case->isClosed() || $this->conditions->holds('all', $node['params']['filters'], $case) !== true) {
                    continue;
                }

                $occurrence = $this->next($start, $recurring, $today);

                $run = WorkflowRun::query()->createOrFirst(
                    [
                        'workflow_definition_id' => $version->workflow_definition_id,
                        'case_id' => $case->id,
                        'dedupe_key' => 'yearly:'.($recurring?->public_id ?? $node['params']['anchor']).':'.$occurrence['occurs_on'],
                    ],
                    [
                        'workflow_version_id' => $version->id,
                        'status' => WorkflowRunStatus::Running,
                        'current_node_id' => $node['id'],
                        ...$occurrence,
                    ],
                );

                if ($run->wasRecentlyCreated) {
                    ($this->advance)($run);
                    $started++;
                }
            }
        }

        return $started;
    }

    /**
     * The occurrence a test run of a yearly graph plays through: the next
     * one of the case's first stored date, null without one.
     *
     * @return array{recurring_date_id: int|null, occurs_on: string, occurrence: int}|null
     */
    public function occurrence(string $anchor, ClientCase $case): ?array
    {
        $first = $this->dates($anchor, $case)->first();

        return $first === null ? null : $this->next($first[1], $first[2], CarbonImmutable::now(StudioSettings::current()->localTimezone())->startOfDay());
    }

    /** @return Collection<int, array{ClientCase, CarbonImmutable, RecurringDate|null}> */
    private function dates(string $anchor, ?ClientCase $only): Collection
    {
        if ($anchor === 'shoot_date') {
            return ClientCase::query()
                ->when($only, fn ($query) => $query->whereKey($only->getKey()))
                ->whereNull('closed_at')
                ->whereHas('shoots', fn ($query) => $query->uncancelled()->whereNotNull('date'))
                ->get()
                ->map(fn (ClientCase $case) => [$case, $this->anchors->date('shoot_date', $case), null]);
        }

        return RecurringDate::query()
            ->where('kind', $anchor)
            ->when($only, fn ($query) => $query->where('case_id', $only->getKey()))
            ->with('case')
            ->get()
            ->map(fn (RecurringDate $date) => [$date->case, $date->date, $date]);
    }

    /**
     * The first day on or after $today the date comes round, never in its
     * own year; 29 February falls on the 28th in other years.
     *
     * @return array{recurring_date_id: int|null, occurs_on: string, occurrence: int}
     */
    private function next(CarbonImmutable $start, ?RecurringDate $recurring, CarbonImmutable $today): array
    {
        $on = function (int $year) use ($start, $today) {
            $first = CarbonImmutable::create($year, $start->month, 1, 0, 0, 0, $today->getTimezone());

            return $first->day(min($start->day, $first->daysInMonth));
        };

        $year = max($start->year + 1, $today->year);

        if ($on($year)->lt($today)) {
            $year++;
        }

        return ['recurring_date_id' => $recurring?->id, 'occurs_on' => $on($year)->toDateString(), 'occurrence' => $year - $start->year];
    }
}
