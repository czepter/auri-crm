<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\CountWorkflowFailure;
use App\Automation\Actions\RetryWorkflowRun;
use App\Automation\Actions\StopWorkflowRun;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowStep;
use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WorkflowEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class ErrorStopAction implements WorkflowAction
{
    public static bool $fail = true;

    public static int $calls = 0;

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        self::$calls++;

        if (self::$fail) {
            throw new RuntimeException('boom');
        }

        return WorkflowStepResult::Sent;
    }
}

beforeEach(function () {
    Notification::fake();
    ErrorStopAction::$fail = true;
    ErrorStopAction::$calls = 0;
    app(WorkflowActions::class)->register('note', ErrorStopAction::class);
});

function errorStopWorkflow(): WorkflowDefinition
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => WorkflowMode::Draft]);
    $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
            ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'note', 'text' => 'x'], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);

    return $definition;
}

function errorStopRun(WorkflowDefinition $definition, WorkflowRunStatus $status = WorkflowRunStatus::Running): WorkflowRun
{
    return WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $definition->published->id,
        'case_id' => ClientCase::factory()->create()->id,
        'status' => $status,
        'current_node_id' => 'start',
        'dedupe_key' => fake()->unique()->uuid(),
    ]);
}

function advanceRun(WorkflowRun $run): WorkflowRun
{
    return app(AdvanceWorkflowRun::class)($run);
}

function stopNotices(User $owner): int
{
    return Notification::sent($owner, AutomationReminder::class)->filter(fn ($notice) => str_contains($notice->subject(), 'gestoppt'))->count();
}

it('counts a finally failed run once, also when it is retried and fails again', function () {
    $definition = errorStopWorkflow();
    $first = advanceRun(errorStopRun($definition));
    advanceRun(errorStopRun($definition));

    expect($definition->refresh()->consecutive_failures)->toBe(2)
        ->and($first->failure_counted_at)->not->toBeNull();

    expect(app(RetryWorkflowRun::class)($first))->toBeTrue()
        ->and($first->refresh()->status)->toBe(WorkflowRunStatus::Failed)
        ->and($definition->refresh()->consecutive_failures)->toBe(2);
});

it('resets the count when a run finishes done and ignores stopped runs', function () {
    $definition = errorStopWorkflow();
    advanceRun(errorStopRun($definition));
    advanceRun(errorStopRun($definition));
    (app(StopWorkflowRun::class))(errorStopRun($definition, WorkflowRunStatus::Waiting), WorkflowReason::CaseClosed);

    expect($definition->refresh()->consecutive_failures)->toBe(2);

    ErrorStopAction::$fail = false;
    advanceRun(errorStopRun($definition));

    expect($definition->refresh()->consecutive_failures)->toBe(0)
        ->and($definition->stopped_at)->toBeNull();
});

it('stops the workflow on the fifth failure in a row, once', function () {
    $owner = staffMember(StaffRole::Admin);
    $definition = errorStopWorkflow();
    $waiting = errorStopRun($definition, WorkflowRunStatus::Waiting);
    $queued = errorStopRun($definition);

    foreach (range(1, 4) as $_) {
        advanceRun(errorStopRun($definition));
    }

    expect($definition->refresh()->stopped_at)->toBeNull()
        ->and(stopNotices($owner))->toBe(0);

    $fifth = advanceRun(errorStopRun($definition));

    expect($definition->refresh()->stopped_at)->not->toBeNull()
        ->and($definition->stopped_reason)->toBe('errors')
        ->and($definition->consecutive_failures)->toBe(5)
        ->and($waiting->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($waiting->logs()->sole()->reason_code)->toBe('error_stop')
        ->and($queued->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($fifth->status)->toBe(WorkflowRunStatus::Failed)
        ->and(stopNotices($owner))->toBe(1)
        ->and(AuditLog::where('event', 'workflow.stopped_on_errors')->where('subject', $definition->public_id)->count())->toBe(1);

    $late = errorStopRun($definition, WorkflowRunStatus::Failed);
    app(CountWorkflowFailure::class)->failed($late);

    expect($definition->refresh()->consecutive_failures)->toBe(5)
        ->and(stopNotices($owner))->toBe(1)
        ->and(AuditLog::where('event', 'workflow.stopped_on_errors')->count())->toBe(1);
});

it('stops a run of a stopped workflow before its next step', function () {
    $definition = errorStopWorkflow();
    $definition->update(['stopped_at' => now(), 'stopped_reason' => 'errors']);

    $run = advanceRun(errorStopRun($definition));

    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe('error_stop')
        ->and(ErrorStopAction::$calls)->toBe(0);
});

it('starts no runs from events while stopped and none are replayed on resume', function () {
    $definition = errorStopWorkflow();
    $definition->update(['stopped_at' => now(), 'stopped_reason' => 'errors', 'consecutive_failures' => 5]);
    $case = ClientCase::factory()->create();

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect($definition->runs()->count())->toBe(0);

    ErrorStopAction::$fail = false;
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/workflows/{$definition->public_id}/fortsetzen")
        ->assertRedirect();

    expect($definition->refresh()->stopped_at)->toBeNull()
        ->and($definition->stopped_reason)->toBeNull()
        ->and($definition->consecutive_failures)->toBe(0)
        ->and($definition->runs()->count())->toBe(0)
        ->and(AuditLog::where('event', 'workflow.resumed')->where('subject', $definition->public_id)->count())->toBe(1);

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect($definition->runs()->sole()->status)->toBe(WorkflowRunStatus::Done);
});

it('leaves resuming to the owner', function (StaffRole $role) {
    $definition = errorStopWorkflow();
    $definition->update(['stopped_at' => now(), 'stopped_reason' => 'errors']);

    $this->actingAs(staffMember($role), 'staff')
        ->post("/workflows/{$definition->public_id}/fortsetzen")
        ->assertNotFound();

    expect($definition->refresh()->stopped_at)->not->toBeNull()
        ->and(AuditLog::where('event', 'workflow.resumed')->count())->toBe(0);
})->with([StaffRole::Manager, StaffRole::Contributor]);
