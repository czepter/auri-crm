<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\ChangeWorkflowMode;
use App\Automation\Actions\RecoverWorkflowRuns;
use App\Automation\Actions\StopWorkflowRun;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Actions\WakeWorkflowRun;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\RetryableStepFailure;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\BookedVia;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Support\NotificationPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class RecordingWorkflowAction implements WorkflowAction
{
    /** @var list<WorkflowStep> */
    public static array $steps = [];

    public static array $missing = [];

    /** @var (Closure(WorkflowStep): void)|null */
    public static ?Closure $during = null;

    public function missingFacts(array $params, ClientCase $case): array
    {
        return self::$missing;
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        self::$steps[] = $step;

        if (self::$during !== null) {
            (self::$during)($step);
        }

        return $step->send ? WorkflowStepResult::Sent : WorkflowStepResult::Draft;
    }
}

beforeEach(function () {
    RecordingWorkflowAction::$steps = [];
    RecordingWorkflowAction::$missing = [];
    RecordingWorkflowAction::$during = null;
    app(WorkflowActions::class)->register('message', RecordingWorkflowAction::class);
    config(['automation.workflow_auto_send' => true]);
    app(WorkflowActions::class)->register('task', RecordingWorkflowAction::class);
    Notification::fake();
});

function mailNode(string $next = 'end'): array
{
    return ['type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => true], 'next' => $next];
}

/** @param  array<string, array<string, mixed>>  $nodes keyed by id, a trigger `start` and an `end` added */
function interpreterRun(array $nodes, WorkflowMode $mode = WorkflowMode::Draft, ?ClientCase $case = null, string $first = 'a'): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => $mode]);
    $graph = ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => $first],
        ...collect($nodes)->map(fn ($node, $id) => ['id' => $id, ...$node])->values(),
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => $graph,
        'published_at' => now(),
    ]);

    if ($case === null) {
        $case = ClientCase::factory()->create();
        $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    }

    return WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]);
}

function advance(WorkflowRun $run): WorkflowRun
{
    return app(AdvanceWorkflowRun::class)($run);
}

it('walks to the end and drafts by default', function () {
    $run = advance(interpreterRun(['a' => mailNode()]));

    expect($run->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->current_node_id)->toBe('end')
        ->and($run->lease_owner)->toBeNull()
        ->and(RecordingWorkflowAction::$steps)->toHaveCount(1)
        ->and(RecordingWorkflowAction::$steps[0]->send)->toBeFalse()
        ->and(RecordingWorkflowAction::$steps[0]->effectKey)->toBe("{$run->public_id}:a")
        ->and($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Draft)
        ->effect_key->toBe("{$run->public_id}:a")
        ->channel->toBe('mail')
        ->version->toBe(1);
});

it('sends only in automatic mode with every fact present', function () {
    $run = advance(interpreterRun(['a' => mailNode()], WorkflowMode::Automatic));
    expect($run->logs()->sole()->result)->toBe(WorkflowStepResult::Sent);

    RecordingWorkflowAction::$missing = ['Shooting-Datum'];
    $run = advance(interpreterRun(['a' => mailNode()], WorkflowMode::Automatic));

    expect($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Draft)
        ->reason_code->toBe(WorkflowReason::MissingFacts->value);
});

it('lets a second worker do nothing while the first holds the run', function () {
    $run = interpreterRun(['a' => mailNode('b'), 'b' => mailNode()]);
    $inner = null;
    RecordingWorkflowAction::$during = function () use ($run, &$inner) {
        RecordingWorkflowAction::$during = null;
        $inner = advance(WorkflowRun::find($run->id));
    };

    $run = advance($run);

    expect($inner->current_node_id)->toBe('a')
        ->and($run->status)->toBe(WorkflowRunStatus::Done)
        ->and(collect(RecordingWorkflowAction::$steps)->pluck('nodeId')->all())->toBe(['a', 'b'])
        ->and(advance($run)->logs()->count())->toBe(2);
});

it('fails instead of repeating a step that crashed mid-way', function () {
    $user = User::factory()->create();
    $run = interpreterRun(['a' => mailNode()]);
    $run->forceFill([
        'current_node_id' => 'a',
        'effect_node_id' => 'a',
        'lease_owner' => fake()->uuid(),
        'leased_until' => now()->subMinute(),
    ])->save();

    app(RecoverWorkflowRuns::class)();
    $run->refresh();

    expect(RecordingWorkflowAction::$steps)->toBe([])
        ->and($run->status)->toBe(WorkflowRunStatus::Failed)
        ->and($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Failed)
        ->reason_code->toBe(WorkflowReason::Interrupted->value);
    Notification::assertSentTo($user, AutomationReminder::class);
});

it('moves past a step whose log was written before the crash', function () {
    $run = interpreterRun(['a' => mailNode()]);
    $run->forceFill(['current_node_id' => 'a', 'lease_owner' => fake()->uuid(), 'leased_until' => now()->subMinute()])->save();
    $run->log('a', WorkflowStepResult::Draft, channel: 'mail', effectKey: $run->effectKey('a'));

    $run = advance($run);

    expect(RecordingWorkflowAction::$steps)->toBe([])
        ->and($run->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->logs()->count())->toBe(1);
});

it('retries a retryable step after its lease runs out, then gives up', function () {
    $run = interpreterRun(['a' => mailNode()]);
    RecordingWorkflowAction::$during = fn () => throw new RetryableStepFailure('SMTP down');

    $run = advance($run);
    expect($run->status)->toBe(WorkflowRunStatus::Running)
        ->and($run->effect_node_id)->toBeNull()
        ->and(advance($run)->failures)->toBe(0);

    foreach (range(1, AdvanceWorkflowRun::MAX_FAILURES) as $attempt) {
        $this->travel(AdvanceWorkflowRun::LEASE_SECONDS + 1)->seconds();
        app(RecoverWorkflowRuns::class)();
    }

    expect(RecordingWorkflowAction::$steps)->toHaveCount(AdvanceWorkflowRun::MAX_FAILURES)
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Failed)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::TooManyFailures->value);
});

it('fails on an error that leaves the step in doubt', function () {
    RecordingWorkflowAction::$during = fn () => throw new RuntimeException('boom');

    $run = advance(interpreterRun(['a' => mailNode('b'), 'b' => mailNode()]));

    expect($run->status)->toBe(WorkflowRunStatus::Failed)
        ->and($run->current_node_id)->toBe('a')
        ->and($run->effect_node_id)->toBeNull()
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::StepFailed->value)
        ->and(RecordingWorkflowAction::$steps)->toHaveCount(1);
});

it('wakes a waiting run once when its event arrives twice', function () {
    $run = interpreterRun([
        'a' => ['type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 4, 'unit' => 'days']], 'on_event' => 'b', 'on_timeout' => 'end'],
        'b' => mailNode(),
    ]);

    $run = advance($run);
    expect($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->wait_event['event'])->toBe('customer_replied')
        ->and($run->wait_deadline->toIso8601String())->toBe(now()->addDays(4)->utc()->toIso8601String());

    $wake = app(WakeWorkflowRun::class);
    $stale = WorkflowRun::find($run->id);

    expect($wake($run, 'on_event'))->toBeTrue()
        ->and($wake($stale, 'on_event'))->toBeFalse()
        ->and($wake($stale, 'on_timeout'))->toBeFalse()
        ->and(RecordingWorkflowAction::$steps)->toHaveCount(1)
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Done);
});

it('reckons a duration wait in studio time', function () {
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
    $this->travelTo('2026-10-24 12:00:00');

    $run = advance(interpreterRun(['a' => ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 1, 'unit' => 'days'], 'next' => 'end']]));

    // The clocks go back overnight: a day later in Berlin is 25 hours later in UTC.
    expect($run->wake_at->utc()->toDateTimeString())->toBe('2026-10-25 13:00:00');
});

it('skips actions while the studio is paused', function () {
    StudioSettings::current()->forceFill(['workflows_paused' => true])->save();
    StudioSettings::forgetCurrent();

    $run = advance(interpreterRun(['a' => mailNode()], WorkflowMode::Automatic));

    expect(RecordingWorkflowAction::$steps)->toBe([])
        ->and($run->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::StudioPaused->value);
});

it('stops a run of an off workflow before any step, also after the workflow is switched on again', function () {
    $run = interpreterRun(['a' => ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 2, 'unit' => 'days'], 'next' => 'b'], 'b' => mailNode()]);
    $run = advance($run);
    $run->definition->update(['mode' => WorkflowMode::Off]);

    $this->travel(3)->days();
    app(WakeWorkflowRun::class)($run->refresh());
    $run->definition->update(['mode' => WorkflowMode::Automatic]);
    advance($run->refresh());
    app(TickWorkflowRuns::class)();

    expect(RecordingWorkflowAction::$steps)->toBe([])
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->latest('id')->first())
        ->result->toBe(WorkflowStepResult::Stopped)
        ->reason_code->toBe(WorkflowReason::ModeOff->value);
});

it('stops the open runs when a workflow is switched off and leaves its tasks', function () {
    $run = advance(interpreterRun([
        'a' => ['type' => 'action', 'params' => ['kind' => 'task', 'title' => 'Nachfassen', 'due_in_days' => 1], 'next' => 'w'],
        'w' => ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 2, 'unit' => 'days'], 'next' => 'b'],
        'b' => mailNode(),
    ]));
    $task = Task::factory()->create(['workflow_run_id' => $run->id]);

    app(ChangeWorkflowMode::class)($run->definition, WorkflowMode::Off, null);
    $run->definition->update(['mode' => WorkflowMode::Draft]);
    $this->travel(3)->days();
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->wake_at)->toBeNull()
        ->and(RecordingWorkflowAction::$steps)->toHaveCount(1)
        ->and($task->fresh())->not->toBeNull()
        ->and($run->logs()->where('reason_code', WorkflowReason::ModeOff->value)->count())->toBe(1);
});

it('skips a switched-off step and goes on to the next', function () {
    $run = advance(interpreterRun([
        'a' => [...mailNode('b'), 'params' => [...mailNode()['params'], 'off' => true]],
        'b' => ['type' => 'action', 'params' => ['kind' => 'task', 'title' => 'Nachfassen', 'due_in_days' => 1], 'next' => 'end'],
    ], WorkflowMode::Automatic));

    expect($run->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingWorkflowAction::$steps)->toHaveCount(1)
        ->and(RecordingWorkflowAction::$steps[0]->nodeId)->toBe('b')
        ->and($run->logs()->where('node_id', 'a')->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::StepOff->value);
});

it('ends at a wait when every step behind it is switched off', function () {
    $off = fn (string $next) => [...mailNode($next), 'params' => [...mailNode()['params'], 'off' => true]];
    $wait = ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 3, 'unit' => 'days'], 'next' => 'b'];

    $run = advance(interpreterRun(['w' => $wait, 'b' => $off('end')], first: 'w'));

    expect($run->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->current_node_id)->toBe('w')
        ->and($run->wake_at)->toBeNull()
        ->and($run->logs()->sole())
        ->node_id->toBe('w')
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::StepOff->value);

    $run = advance(interpreterRun(['w' => $wait, 'b' => mailNode('end')], first: 'w'));

    expect($run->status)->toBe(WorkflowRunStatus::Waiting);
});

it('stops when every recipient has unsubscribed', function () {
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create();
    $case->attachContact($contact, CaseContactRole::Primary);
    app(NotificationPreferences::class)->set($contact, '*', 'mail', false);

    $run = advance(interpreterRun(['a' => mailNode()], WorkflowMode::Automatic, $case));

    expect(RecordingWorkflowAction::$steps)->toBe([])
        ->and($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::Unsubscribed->value);
});

it('never sends WhatsApp without a stored opt-in, it leaves a task to send by hand', function () {
    $node = mailNode();
    $node['params']['channel'] = 'whatsapp';
    unset($node['params']['subject']);

    $run = advance(interpreterRun(['a' => $node], WorkflowMode::Automatic));

    expect(RecordingWorkflowAction::$steps)->toBe([])
        ->and($run->logs()->where('node_id', 'a')->sole()->result)->toBe(WorkflowStepResult::Draft)
        ->and(Task::where('workflow_run_id', $run->id)->sole()->send_channel)->toBe('whatsapp');
});

it('decides a branch when the run reaches it', function () {
    $case = ClientCase::factory()->create(['type' => 'wedding']);
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $branch = fn (array $rules) => ['a' => ['type' => 'branch', 'params' => ['match' => 'all', 'rules' => $rules], 'then' => 'b', 'else' => 'end'], 'b' => mailNode()];

    advance(interpreterRun($branch([['condition' => 'project_type', 'values' => ['wedding']]]), case: $case));
    expect(RecordingWorkflowAction::$steps)->toHaveCount(1);

    $run = advance(interpreterRun($branch([['condition' => 'calendar_free', 'is' => true]]), case: $case));
    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::ConditionUnknown->value)
        ->and(RecordingWorkflowAction::$steps)->toHaveCount(1);
});

it('stops on a closed case and on a stop from outside', function () {
    $run = interpreterRun(['a' => mailNode()]);
    $run->case->forceFill(['closed_at' => now(), 'close_outcome' => LeadOutcome::Lost])->save();

    expect(advance($run))
        ->status->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::CaseClosed->value);

    $waiting = advance(interpreterRun(['a' => ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 2, 'unit' => 'days'], 'next' => 'b'], 'b' => mailNode()]));
    $stop = app(StopWorkflowRun::class);

    expect($stop($waiting, WorkflowReason::CustomerReplied))->toBeTrue()
        ->and($stop($waiting, WorkflowReason::CustomerReplied))->toBeFalse()
        ->and(app(WakeWorkflowRun::class)($waiting->refresh()))->toBeFalse()
        ->and($waiting->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($waiting->wake_at)->toBeNull()
        ->and(WorkflowRunLog::query()->where('workflow_run_id', $waiting->id)->sole())
        ->result->toBe(WorkflowStepResult::Stopped)
        ->reason_text->toBe('Kunde hat geantwortet')
        ->and(RecordingWorkflowAction::$steps)->toBe([]);
});

it('stops a lead-phase run that wakes on a case booked before, and sends nothing', function () {
    $run = advance(interpreterRun(['a' => ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 2, 'unit' => 'days'], 'next' => 'b'], 'b' => mailNode()], WorkflowMode::Automatic));
    $run->case->forceFill(['booked_at' => now(), 'booked_via' => BookedVia::Manual])->save();

    app(WakeWorkflowRun::class)($run->refresh());

    expect($run->refresh())->status->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::CaseBooked->value)
        ->and(RecordingWorkflowAction::$steps)->toBe([]);
});

it('stops at an action kind no handler runs yet', function () {
    app()->instance(WorkflowActions::class, new WorkflowActions);

    $run = advance(interpreterRun(['a' => mailNode()]));

    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::ActionUnavailable->value);
});
