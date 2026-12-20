<?php

use App\Automation\Actions\SimulateWorkflow;
use App\Automation\Data\WorkflowSimulationStep;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

class ForbiddenWorkflowAction implements WorkflowAction
{
    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        throw new LogicException('A dry run must never run a handler.');
    }
}

beforeEach(function () {
    app(WorkflowActions::class)->register('message', ForbiddenWorkflowAction::class);
    config(['automation.workflow_auto_send' => true]);
    Notification::fake();
    Mail::fake();
    Queue::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
});

function simulationCase(): ClientCase
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    return $case;
}

/** An inquiry follow-up: mail, wait up to three days for a reply, then a reminder a day later. */
function followUpGraph(): array
{
    $mail = fn (string $id, string $next) => ['id' => $id, 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => true], 'next' => $next];

    return ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'm1'],
        $mail('m1', 'reply'),
        ['id' => 'reply', 'type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 3, 'unit' => 'days']], 'on_event' => 'answered', 'on_timeout' => 'pause'],
        ['id' => 'answered', 'type' => 'end', 'params' => []],
        ['id' => 'pause', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 1, 'unit' => 'days'], 'next' => 'm2'],
        $mail('m2', 'end'),
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
}

/** @param  list<WorkflowSimulationStep>  $steps */
function path(array $steps): array
{
    return array_map(fn (WorkflowSimulationStep $step) => [$step->nodeId, $step->at->utc()->toDateTimeString(), $step->result?->value], $steps);
}

it('plays the timeout path through with reckoned times and sends nothing', function () {
    $start = CarbonImmutable::parse('2026-10-23 08:00:00', 'UTC');

    $simulation = app(SimulateWorkflow::class)(followUpGraph(), simulationCase(), start: $start);

    // The clocks go back on 25 October: three days in Berlin are 73 hours in UTC.
    expect($simulation->status)->toBe(WorkflowRunStatus::Done)
        ->and(path($simulation->steps))->toBe([
            ['start', '2026-10-23 08:00:00', null],
            ['m1', '2026-10-23 08:00:00', 'sent'],
            ['reply', '2026-10-23 08:00:00', null],
            ['pause', '2026-10-26 09:00:00', null],
            ['m2', '2026-10-27 09:00:00', 'sent'],
            ['end', '2026-10-27 09:00:00', null],
        ])
        ->and($simulation->steps[2]->until->utc()->toDateTimeString())->toBe('2026-10-26 09:00:00')
        ->and($simulation->steps[3]->until->utc()->toDateTimeString())->toBe('2026-10-27 09:00:00');

    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
    expect(WorkflowDefinition::count() + WorkflowRun::count() + WorkflowRunLog::count())->toBe(0);
});

it('stops the follow-up when the customer replies before the deadline', function () {
    $start = CarbonImmutable::parse('2026-03-02 09:00:00', 'UTC');

    $simulation = app(SimulateWorkflow::class)(followUpGraph(), simulationCase(), [
        ['at' => $start->addDays(5), 'event' => 'customer_replied'],
        ['at' => $start->subDay(), 'event' => 'customer_replied'],
        ['at' => $start->addDay(), 'event' => 'studio_replied'],
        ['at' => $start->addDays(2)->toIso8601String(), 'event' => 'customer_replied'],
    ], WorkflowMode::Draft, $start);

    expect($simulation->status)->toBe(WorkflowRunStatus::Done)
        ->and(path($simulation->steps))->toBe([
            ['start', '2026-03-02 09:00:00', null],
            ['m1', '2026-03-02 09:00:00', 'draft'],
            ['reply', '2026-03-02 09:00:00', null],
            ['answered', '2026-03-04 09:00:00', null],
        ]);
});

it('ends waiting when no event and no deadline would wake the run', function () {
    $graph = followUpGraph();
    unset($graph['nodes'][2]['params']['timeout']);

    $simulation = app(SimulateWorkflow::class)($graph, simulationCase());

    expect($simulation->status)->toBe(WorkflowRunStatus::Waiting)
        ->and(collect($simulation->steps)->last())
        ->nodeId->toBe('reply')
        ->until->toBeNull();
});

it('notifies nobody when the simulated run fails and leaves the clock alone', function () {
    $this->travelTo('2026-05-01 10:00:00');
    $graph = followUpGraph();
    $graph['nodes'][1]['next'] = 'gone';

    $simulation = app(SimulateWorkflow::class)($graph, simulationCase(), start: now()->addYear());

    expect($simulation->status)->toBe(WorkflowRunStatus::Failed)
        ->and(collect($simulation->steps)->last())
        ->nodeId->toBe('m1')
        ->and(now()->toDateTimeString())->toBe('2026-05-01 10:00:00');

    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});

it('reports why a run stopped', function () {
    $case = simulationCase();
    $graph = followUpGraph();
    $graph['nodes'][1]['params']['channel'] = 'whatsapp';

    $simulation = app(SimulateWorkflow::class)($graph, $case);

    expect($simulation->steps[1])
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason->toBe(WorkflowReason::NoConsent);
});
