<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowClock;
use App\Automation\Support\WorkflowsBehind;
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class CountingWorkflowAction implements WorkflowAction
{
    /** @var list<WorkflowStep> */
    public static array $steps = [];

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        self::$steps[] = $step;

        return $step->send ? WorkflowStepResult::Sent : WorkflowStepResult::Draft;
    }
}

beforeEach(function () {
    CountingWorkflowAction::$steps = [];
    app(WorkflowActions::class)->register('message', CountingWorkflowAction::class);
    config(['automation.workflow_auto_send' => true]);
    Notification::fake();
    studioSettings(['timezone' => 'Europe/Berlin']);
});

function studioSettings(array $values): void
{
    StudioSettings::current()->forceFill($values)->save();
    StudioSettings::forgetCurrent();
}

/** start → wait `w` → mail `a` → end */
function scheduledRun(array $wait, WorkflowMode $mode = WorkflowMode::Draft, array $waitEdges = ['next' => 'a']): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Nachfassen', 'mode' => $mode]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => $wait, ...$waitEdges],
            ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => true], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]);

    return app(AdvanceWorkflowRun::class)($run);
}

function tick(): array
{
    return app(TickWorkflowRuns::class)();
}

it('reckons offsets on the studio clock across the clock change', function (string $from, int $amount, string $unit, ?string $time, string $utc) {
    $at = app(WorkflowClock::class)->offset(CarbonImmutable::parse($from, 'Europe/Berlin'), $amount, $unit, $time);

    expect($at->tzName)->toBe('UTC')
        ->and($at->toDateTimeString())->toBe($utc);
})->with([
    'a day over spring forward keeps 09:00' => ['2027-03-27 09:00', 1, 'days', null, '2027-03-28 07:00:00'],
    'a day over fall back keeps 09:00' => ['2027-10-30 09:00', 1, 'days', null, '2027-10-31 08:00:00'],
    'hours count elapsed time' => ['2027-03-28 00:30', 3, 'hours', null, '2027-03-28 02:30:00'],
    '7 days before the shoot at 09:00' => ['2027-04-03 15:00', -7, 'days', '09:00', '2027-03-27 08:00:00'],
    'a missing hour moves forward by the gap' => ['2027-03-27 12:00', 1, 'days', '02:30', '2027-03-28 01:30:00'],
    'a doubled hour is its standard-time occurrence' => ['2027-10-30 12:00', 1, 'days', '02:30', '2027-10-31 01:30:00'],
    'the same from the summer side' => ['2027-10-31 00:30', 0, 'days', '02:30', '2027-10-31 01:30:00'],
    'a month never overflows' => ['2027-01-31 10:00', 1, 'months', null, '2027-02-28 09:00:00'],
]);

it('wakes due runs on the tick and leaves the rest waiting', function () {
    $this->travelTo('2027-03-27 08:00:00');
    $due = scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'days']);
    $later = scheduledRun(['kind' => 'duration', 'amount' => 2, 'unit' => 'days']);

    // 09:00 in Berlin on both days; the clocks went forward in between.
    expect($due->wake_at->toDateTimeString())->toBe('2027-03-28 07:00:00');

    $this->travelTo('2027-03-28 06:59:00');
    expect(tick()['woken'])->toBe(0);

    $this->travelTo('2027-03-28 07:00:00');
    $metrics = tick();

    expect($metrics)->toMatchArray(['woken' => 1, 'max_delay_seconds' => 0, 'open' => 1, 'failed' => 0])
        ->and($due->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and($later->refresh()->status)->toBe(WorkflowRunStatus::Waiting)
        ->and(CountingWorkflowAction::$steps)->toHaveCount(1)
        ->and(tick()['woken'])->toBe(0)
        ->and(CountingWorkflowAction::$steps)->toHaveCount(1);
});

it('catches up a missed step within the grace and skips it as late beyond', function (int $hoursDown, WorkflowStepResult $result) {
    $this->travelTo('2027-05-01 10:00:00');
    $run = scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'days']);

    $this->travelTo(now()->addDay()->addHours($hoursDown));
    tick();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->logs()->sole()->result)->toBe($result)
        ->and(CountingWorkflowAction::$steps)->toHaveCount($result === WorkflowStepResult::Skipped ? 0 : 1);
})->with([
    'down 23 hours' => [23, WorkflowStepResult::Draft],
    'down 25 hours' => [25, WorkflowStepResult::Skipped],
]);

it('reads the grace from the studio and names a late skip', function () {
    studioSettings(['workflow_grace_hours' => 48]);
    $this->travelTo('2027-05-01 10:00:00');
    $kept = scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'days']);
    $this->travelTo(now()->addDays(2));
    tick();

    studioSettings(['workflow_grace_hours' => 1]);
    $late = scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'hours']);
    $this->travelTo(now()->addHours(3));
    tick();

    expect($kept->logs()->sole()->result)->toBe(WorkflowStepResult::Draft)
        ->and($late->logs()->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::Late->value)
        ->reason_text->toBe('Verspätet');
});

it('takes the timeout edge of an event wait once its deadline passes', function () {
    $this->travelTo('2027-05-01 10:00:00');
    $run = scheduledRun(
        ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 2, 'unit' => 'days']],
        waitEdges: ['on_event' => 'end', 'on_timeout' => 'a'],
    );

    $this->travelTo(now()->addDays(2));
    tick();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(CountingWorkflowAction::$steps)->toHaveCount(1);
});

it('holds a customer send until the studio send window opens', function () {
    studioSettings(['workflow_send_from' => '08:00', 'workflow_send_until' => '20:00']);
    $this->travelTo('2027-05-01 19:30:00');
    $run = scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'hours'], WorkflowMode::Automatic);

    $this->travelTo('2027-05-01 20:30:00');
    tick();

    // 22:30 in Berlin: the mail waits at its own step for 08:00.
    expect($run->refresh())
        ->status->toBe(WorkflowRunStatus::Waiting)
        ->current_node_id->toBe('a')
        ->and($run->wake_at->toDateTimeString())->toBe('2027-05-02 06:00:00')
        ->and(CountingWorkflowAction::$steps)->toBe([]);

    $this->travelTo('2027-05-02 06:00:00');
    tick();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(CountingWorkflowAction::$steps)->toHaveCount(1)
        ->and(CountingWorkflowAction::$steps[0]->send)->toBeTrue();
});

it('lets a draft through outside the send window', function () {
    studioSettings(['workflow_send_from' => '08:00', 'workflow_send_until' => '20:00']);
    $this->travelTo('2027-05-01 20:30:00');

    $run = scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'hours']);
    $this->travelTo(now()->addHour());
    tick();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(CountingWorkflowAction::$steps)->toHaveCount(1);
});

it('opens an overnight send window on either side of midnight', function (string $at, string $sendable) {
    studioSettings(['workflow_send_from' => '22:00', 'workflow_send_until' => '06:00']);

    expect(app(WorkflowClock::class)->sendable(CarbonImmutable::parse($at, 'Europe/Berlin'))->toDateTimeString())->toBe($sendable);
})->with([
    'inside before midnight' => ['2027-05-01 23:00', '2027-05-01 21:00:00'],
    'inside after midnight' => ['2027-05-02 05:00', '2027-05-02 03:00:00'],
    'outside waits for 22:00' => ['2027-05-02 12:00', '2027-05-02 20:00:00'],
]);

it('reports a tick that wakes runs long after they were due', function () {
    Exceptions::fake();
    $this->travelTo('2027-05-01 10:00:00');
    scheduledRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'hours']);

    $this->travelTo(now()->addHours(3));
    $metrics = tick();

    expect($metrics['max_delay_seconds'])->toBe(7200);
    Exceptions::assertReported(fn (WorkflowsBehind $e) => $e->seconds === 7200);
});
