<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Models\StudioSettings;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class RecordingRescheduleAction implements WorkflowAction
{
    /** @var list<string> */
    public static array $nodes = [];

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        self::$nodes[] = $step->nodeId;

        return WorkflowStepResult::Draft;
    }
}

beforeEach(function () {
    RecordingRescheduleAction::$nodes = [];
    app(WorkflowActions::class)->register('message', RecordingRescheduleAction::class);
    Notification::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
});

/** start → a1 → wait w → a2 → end */
function rescheduleRun(ClientCase $case, array $wait): WorkflowRun
{
    $mail = fn (string $id, string $next) => ['id' => $id, 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo'], 'next' => $next];

    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Erinnerung', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'case_booked', 'filters' => []], 'next' => 'a1'],
            $mail('a1', 'w'),
            ['id' => 'w', 'type' => 'wait', 'params' => $wait, 'next' => 'a2'],
            $mail('a2', 'end'),
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);

    if (! $case->contacts()->exists()) {
        $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    }

    return app(AdvanceWorkflowRun::class)(WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => fake()->uuid(),
    ]));
}

const SEVEN_DAYS_BEFORE_SHOOT = ['kind' => 'relative_date', 'amount' => 7, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'shoot_date', 'time' => '09:00'];

it('moves a wait 7 days before the shoot when the shoot is postponed by 3 weeks, across the clock change', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-04-03']);
    $run = rescheduleRun($case, SEVEN_DAYS_BEFORE_SHOOT);

    expect($run->wake_at->toDateTimeString())->toBe('2027-03-27 08:00:00');

    $shoot->update(['date' => '2027-04-24']);
    $run->refresh();
    $log = $run->logs()->where('result', WorkflowStepResult::Rescheduled)->sole();

    expect($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->wake_at->toDateTimeString())->toBe('2027-04-17 07:00:00')
        ->and($log->reason_code)->toBe(WorkflowReason::Rescheduled->value)
        ->and($log->reason_text)->toBe('Neu terminiert von 27.03.2027 09:00 auf 17.04.2027 09:00');

    $this->travelTo('2027-03-27 08:00:00');
    app(TickWorkflowRuns::class)();
    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Waiting);

    $this->travelTo('2027-04-17 07:00:00');
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingRescheduleAction::$nodes)->toBe(['a1', 'a2']);
});

it('repeats nothing when the new time lies in the past, and skips the late step', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-04-03']);
    $run = rescheduleRun($case, SEVEN_DAYS_BEFORE_SHOOT);

    $this->travelTo('2027-03-20 10:00:00');
    $shoot->update(['date' => '2027-03-22']);
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingRescheduleAction::$nodes)->toBe(['a1'])
        ->and($run->logs()->where('node_id', 'a2')->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::Late->value);
});

it('leaves runs on other anchors, other waits and other cases alone, and marks open drafts stale', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-04-03']);
    $other = ClientCase::factory()->create();
    Shoot::factory()->for($other, 'case')->primary()->create(['date' => '2027-04-03']);

    $duration = rescheduleRun($case, ['kind' => 'duration', 'amount' => 2, 'unit' => 'days']);
    $elsewhere = rescheduleRun($other, SEVEN_DAYS_BEFORE_SHOOT);
    $run = rescheduleRun($case, SEVEN_DAYS_BEFORE_SHOOT);
    $draft = WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $case->id,
        'node_id' => 'a1',
        'effect_key' => 'k',
        'channel' => 'mail',
        'body' => 'Hallo',
        'contact_ids' => [],
        'missing' => [],
    ]);
    [$durationWake, $elsewhereWake] = [$duration->wake_at, $elsewhere->wake_at];

    $shoot->update(['date' => '2027-04-24']);

    expect($duration->refresh()->wake_at->equalTo($durationWake))->toBeTrue()
        ->and($elsewhere->refresh()->wake_at->equalTo($elsewhereWake))->toBeTrue()
        ->and($draft->refresh()->stale_at)->not->toBeNull();
});

it('moves an installment wait when the installment falls due on another day', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->booked()->create();
    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 100000]);
    $installment = invoiced(PaymentInstallment::factory()->create(['payment_plan_id' => $plan->id, 'due_on' => '2027-03-20']));
    $run = rescheduleRun($case, ['kind' => 'relative_date', 'amount' => 3, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'installment_due', 'time' => '09:00']);

    expect($run->wake_at->toDateTimeString())->toBe('2027-03-17 08:00:00');

    $installment->update(['due_on' => '2027-04-10']);

    expect($run->refresh()->wake_at->toDateTimeString())->toBe('2027-04-07 07:00:00');
});

const THREE_DAYS_AFTER_RATE = ['kind' => 'relative_date', 'amount' => 3, 'unit' => 'days', 'direction' => 'after', 'anchor' => 'installment_due', 'time' => '09:00'];

it('parks an installment wait until the rate is invoiced, then counts from the invoice', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->booked()->create();
    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 100000]);
    $installment = PaymentInstallment::factory()->create(['payment_plan_id' => $plan->id, 'due_on' => '2027-03-20']);
    $run = rescheduleRun($case, THREE_DAYS_AFTER_RATE);

    expect($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->wake_at)->toBeNull();

    $this->travelTo('2027-03-25 10:00:00');
    app(TickWorkflowRuns::class)();
    expect(RecordingRescheduleAction::$nodes)->toBe(['a1']);

    invoiced($installment);

    expect($run->refresh()->wake_at->toDateTimeString())->toBe('2027-03-28 07:00:00')
        ->and($run->logs()->where('result', WorkflowStepResult::Rescheduled)->sole()->reason_text)->toBe('Terminiert auf 28.03.2027 09:00');

    $this->travelTo('2027-03-28 07:00:00');
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingRescheduleAction::$nodes)->toBe(['a1', 'a2']);
});

it('parks a run timed on a rate without an invoice when it wakes', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->booked()->create();
    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 100000]);
    PaymentInstallment::factory()->create(['payment_plan_id' => $plan->id, 'due_on' => '2027-03-20']);
    $run = rescheduleRun($case, THREE_DAYS_AFTER_RATE);
    $run->update(['wake_at' => '2027-03-23 08:00:00', 'wait_anchor' => 'installment_due']);

    $this->travelTo('2027-03-23 08:00:00');
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->wake_at)->toBeNull()
        ->and(RecordingRescheduleAction::$nodes)->toBe(['a1']);
});

it('runs an installment wait as before once the rate has its invoice', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->booked()->create();
    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 100000]);
    invoiced(PaymentInstallment::factory()->create(['payment_plan_id' => $plan->id, 'due_on' => '2027-03-20']));
    $run = rescheduleRun($case, THREE_DAYS_AFTER_RATE);

    expect($run->wake_at->toDateTimeString())->toBe('2027-03-23 08:00:00');

    $this->travelTo('2027-03-23 08:00:00');
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingRescheduleAction::$nodes)->toBe(['a1', 'a2']);
});
