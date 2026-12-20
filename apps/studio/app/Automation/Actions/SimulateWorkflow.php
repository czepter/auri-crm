<?php

namespace App\Automation\Actions;

use App\Automation\Data\WorkflowSimulation;
use App\Automation\Data\WorkflowSimulationStep;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WishDateCalendar;
use App\Crm\Models\ClientCase;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Plays a graph through for one case without waiting and without sending.
 *
 * The real interpreter walks the run, in its dry mode and on a fake clock
 * that jumps straight to the next wake-up, deadline or event. Everything it
 * writes is rolled back, so no other worker ever sees the run.
 */
class SimulateWorkflow
{
    private const CALENDAR = ['wish_date_known', 'calendar_free', 'calendar_conflict', 'short_notice'];

    public function __construct(
        private readonly AdvanceWorkflowRun $advance,
        private readonly StopFollowUps $stopFollowUps,
        private readonly WishDateCalendar $calendar,
    ) {}

    /**
     * @param  array<string, mixed>  $graph  a graph that passes validate()
     * @param  list<array{at: CarbonInterface|string, event: string}>  $events  what happens to the case, in any order
     */
    public function __invoke(
        array $graph,
        ClientCase $case,
        array $events = [],
        WorkflowMode $mode = WorkflowMode::Automatic,
        ?CarbonInterface $start = null,
    ): WorkflowSimulation {
        $clock = Date::getTestNow();
        $entered = [];
        $advance = $this->advance->dryRun(function (string $nodeId) use (&$entered) {
            $entered[$nodeId] = CarbonImmutable::now();
        });
        $wake = new WakeWorkflowRun($advance);

        DB::beginTransaction();

        try {
            Date::setTestNow($start ?? now());

            // Read as the inquiry arrives: by the end of the simulated clock a short-notice date has passed.
            $calendar = collect($graph['nodes'])
                ->filter(fn (array $node) => $node['type'] === 'branch' && collect($node['params']['rules'])->contains(fn (array $rule) => in_array($rule['condition'], self::CALENDAR, true)))
                ->mapWithKeys(fn (array $node) => [$node['id'] => $this->calendar->summary($case)]);

            $run = $this->start($graph, $case, $mode);
            $advance($run);

            $until = [];
            $pending = collect($events)
                ->map(fn (array $event) => ['at' => CarbonImmutable::parse($event['at']), 'event' => $event['event']])
                ->sortBy('at')
                ->values();

            while ($run->status === WorkflowRunStatus::Waiting) {
                $due = $run->wake_at ?? $run->wait_deadline;
                $until[$run->current_node_id] = $due;
                $event = $pending->first(fn (array $event) => $event['at']->gte(now()));

                if ($event !== null && ($due === null || $event['at']->lt($due))) {
                    $pending = $pending->reject(fn (array $other) => $other === $event)->values();
                    Date::setTestNow($event['at']);

                    if ($event['event'] === 'customer_replied') {
                        WorkflowEvent::create(['case_id' => $case->id, 'type' => WorkflowEventType::MessageReceived, 'payload' => [], 'occurred_at' => now()]);
                        ($this->stopFollowUps)($run, WorkflowReason::CustomerReplied);
                        $run->refresh();
                    }

                    if ($run->status === WorkflowRunStatus::Waiting && ($run->wait_event['event'] ?? null) === $event['event']) {
                        $wake($run, 'on_event');
                    }

                    continue;
                }

                if ($due === null) {
                    break;
                }

                Date::setTestNow($due);
                $wake($run, $run->wake_at !== null ? 'next' : 'on_timeout');
            }

            $logs = $run->logs()->get()->keyBy('node_id');
            $types = collect($graph['nodes'])->pluck('type', 'id');

            return new WorkflowSimulation($run->status, collect($entered)->map(fn (CarbonImmutable $at, string $nodeId) => new WorkflowSimulationStep(
                nodeId: $nodeId,
                type: $types[$nodeId],
                at: $at,
                result: $logs->get($nodeId)?->result,
                reason: WorkflowReason::tryFrom((string) $logs->get($nodeId)?->reason_code),
                until: $until[$nodeId] ?? null,
                calendar: $calendar[$nodeId] ?? null,
            ))->values()->all());
        } finally {
            DB::rollBack();
            Date::setTestNow($clock);
        }
    }

    /** @param  array<string, mixed>  $graph */
    private function start(array $graph, ClientCase $case, WorkflowMode $mode): WorkflowRun
    {
        $definition = WorkflowDefinition::create(['key' => 'simulation-'.Str::uuid(), 'name' => 'Testlauf', 'mode' => $mode]);
        $version = $definition->versions()->create([
            'version' => 1,
            'status' => WorkflowVersionStatus::Published,
            'graph' => $graph,
            'published_at' => now(),
        ]);

        return WorkflowRun::create([
            'workflow_definition_id' => $definition->id,
            'workflow_version_id' => $version->id,
            'case_id' => $case->id,
            'status' => WorkflowRunStatus::Running,
            'current_node_id' => collect($graph['nodes'])->firstWhere('type', 'trigger')['id'],
            'dedupe_key' => 'simulation',
        ]);
    }
}
