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
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class RecordingWaitAction implements WorkflowAction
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
    RecordingWaitAction::$nodes = [];
    app(WorkflowActions::class)->register('message', RecordingWaitAction::class);
    Notification::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
});

/** start → wait `w` → its edges, each a mail node named after the edge → end */
function waitingRun(array $wait, array $edges = ['next'], ?ClientCase $case = null): WorkflowRun
{
    $mail = fn (string $id) => ['id' => $id, 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => true], 'next' => 'end'];

    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Nachfassen', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => $wait, ...array_combine($edges, $edges)],
            ...array_map($mail, $edges),
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);
    $case ??= ClientCase::factory()->create();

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

it('waits a duration up to a time of day on the studio clock, across the clock change', function () {
    $this->travelTo('2027-03-27 15:00:00');
    $run = waitingRun(['kind' => 'duration', 'amount' => 1, 'unit' => 'days', 'time' => '09:00']);

    expect($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->wake_at->toDateTimeString())->toBe('2027-03-28 07:00:00');

    $this->travelTo('2027-03-28 07:00:00');
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingWaitAction::$nodes)->toBe(['next']);
});

it('waits for a date relative to the case, across the clock change', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->create();
    Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-04-03']);

    $run = waitingRun(['kind' => 'relative_date', 'amount' => 7, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'shoot_date', 'time' => '09:00'], case: $case);

    expect($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->wake_at->toDateTimeString())->toBe('2027-03-27 08:00:00');

    $after = waitingRun(['kind' => 'relative_date', 'amount' => 1, 'unit' => 'weeks', 'direction' => 'after', 'anchor' => 'shoot_date'], case: $case);

    expect($after->wake_at->toDateTimeString())->toBe('2027-04-09 22:00:00');
});

it('keeps a waiting run on its wall-clock time when the studio changes its zone', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $case = ClientCase::factory()->create();
    Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-04-03']);
    $run = waitingRun(['kind' => 'relative_date', 'amount' => 7, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'shoot_date', 'time' => '09:00'], case: $case);

    app(UpdateStudioSetting::class)('timezone', 'Europe/London');

    expect($run->refresh()->wake_at->toDateTimeString())->toBe('2027-03-27 09:00:00');
});

it('stops with "Datum fehlt" when the case has no such date', function () {
    $run = waitingRun(['kind' => 'relative_date', 'amount' => 3, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'quote_valid_until']);

    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->wake_at)->toBeNull()
        ->and($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Stopped)
        ->reason_code->toBe(WorkflowReason::AnchorMissing->value)
        ->reason_text->toBe('Datum fehlt');
});

it('leaves an anchor already past to the grace', function (string $validUntil, ?WorkflowStepResult $skipped) {
    $this->travelTo('2027-05-10 10:00:00');
    $case = ClientCase::factory()->create();
    Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => $validUntil, 'sent_at' => now()->subWeek()]);

    $run = waitingRun(['kind' => 'relative_date', 'amount' => 0, 'unit' => 'days', 'direction' => 'after', 'anchor' => 'quote_valid_until', 'time' => '09:00'], case: $case);
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingWaitAction::$nodes)->toBe($skipped === null ? ['next'] : [])
        ->and($run->logs()->sole()->result)->toBe($skipped ?? WorkflowStepResult::Draft);
})->with([
    'within the grace, caught up' => ['2027-05-10', null],
    'beyond it, skipped as late' => ['2027-05-01', WorkflowStepResult::Skipped],
]);

it('takes exactly one edge when the event and the timeout come together', function (bool $eventFirst) {
    $this->travelTo('2027-05-01 10:00:00');
    $run = waitingRun(['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 1, 'unit' => 'days']], ['on_event', 'on_timeout']);

    $this->travelTo($run->wait_deadline);
    $reply = fn () => WorkflowEvent::record(WorkflowEventType::MessageReceived, $run->case_id);
    $tick = fn () => app(TickWorkflowRuns::class)();

    $eventFirst ? $reply() : $tick();
    $eventFirst ? $tick() : $reply();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingWaitAction::$nodes)->toBe([$eventFirst ? 'on_event' : 'on_timeout'])
        ->and($run->logs()->count())->toBe(1);
})->with(['event first' => true, 'timeout first' => false]);

it('stops open follow-ups when the customer replies, but lets a wait for the reply take its edge', function () {
    $followUp = waitingRun(['kind' => 'duration', 'amount' => 3, 'unit' => 'days']);
    $case = $followUp->case;
    $awaiting = waitingRun(['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 3, 'unit' => 'days']], ['on_event', 'on_timeout'], $case);

    $this->travel(1)->minutes();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $case->id);

    expect($followUp->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($followUp->logs()->sole()->reason_code)->toBe(WorkflowReason::CustomerReplied->value)
        ->and($awaiting->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(RecordingWaitAction::$nodes)->toBe(['on_event']);
});
