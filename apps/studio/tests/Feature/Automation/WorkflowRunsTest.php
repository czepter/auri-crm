<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\Workflow\MessageAction;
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
use App\Enums\StaffRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class RetryRecordingAction implements WorkflowAction
{
    /** @var list<string> */
    public static array $nodes = [];

    public static bool $fail = false;

    /** @var list<bool> */
    public static array $sends = [];

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        self::$nodes[] = $step->nodeId;
        self::$sends[] = $step->send;

        if (self::$fail) {
            throw new RuntimeException('boom');
        }

        return WorkflowStepResult::Sent;
    }
}

function runsWorkflow(string $name): WorkflowDefinition
{
    $workflow = WorkflowDefinition::create(['key' => str($name)->slug()->toString(), 'name' => $name]);
    $workflow->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'validated_at' => now(),
        'published_at' => now(),
    ]);

    return $workflow;
}

function runsOf(WorkflowDefinition $workflow, string $key): WorkflowRun
{
    return WorkflowRun::create([
        'workflow_definition_id' => $workflow->id,
        'workflow_version_id' => $workflow->published->id,
        'case_id' => ClientCase::factory()->create()->id,
        'status' => WorkflowRunStatus::Done,
        'current_node_id' => 'start',
        'dedupe_key' => $key,
    ]);
}

it('lists the runs of this workflow only', function () {
    $mine = runsWorkflow('Eins');
    $other = runsWorkflow('Zwei');
    $first = runsOf($mine, 'a');
    runsOf($mine, 'b');
    runsOf($other, 'c');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get("/workflows/{$mine->public_id}/laeufe")
        ->assertInertia(fn ($page) => $page
            ->component('Settings/WorkflowRuns')
            ->where('workflow.name', 'Eins')
            ->has('runs', 2)
            ->where('runs.1.case.id', $first->case->public_id));
});

it('hides the runs from everyone but the owner', function () {
    $workflow = runsWorkflow('Eins');

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->get("/workflows/{$workflow->public_id}/laeufe")
        ->assertNotFound();
});

function retryRun(array $steps = ['a']): WorkflowRun
{
    RetryRecordingAction::$nodes = [];
    RetryRecordingAction::$sends = [];
    RetryRecordingAction::$fail = false;
    app(WorkflowActions::class)->register('message', RetryRecordingAction::class);
    config(['automation.workflow_auto_send' => true]);

    $message = fn (string $next) => ['type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => false], 'next' => $next];
    $nodes = [['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => $steps[0]]];

    foreach ($steps as $i => $id) {
        $nodes[] = ['id' => $id, ...$message($steps[$i + 1] ?? 'end')];
    }

    $nodes[] = ['id' => 'end', 'type' => 'end', 'params' => []];

    $workflow = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => WorkflowMode::Automatic]);
    $version = $workflow->versions()->create(['version' => 1, 'status' => WorkflowVersionStatus::Published, 'graph' => ['schema_version' => 1, 'nodes' => $nodes], 'published_at' => now()]);
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    return WorkflowRun::create([
        'workflow_definition_id' => $workflow->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]);
}

function retryUrl(WorkflowRun $run): string
{
    return "/workflows/{$run->definition->public_id}/laeufe/{$run->public_id}/wiederholen";
}

it('retries the failed step once and not the steps before it', function () {
    Notification::fake();
    $run = retryRun(['a', 'b']);
    $run->update(['current_node_id' => 'b']);
    $run->log('a', WorkflowStepResult::Sent, channel: 'mail', effectKey: $run->effectKey('a'));

    RetryRecordingAction::$fail = true;
    app(AdvanceWorkflowRun::class)($run);
    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Failed);

    RetryRecordingAction::$fail = false;
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post(retryUrl($run))->assertRedirect();

    expect(RetryRecordingAction::$nodes)->toBe(['b', 'b'])
        ->and(RetryRecordingAction::$sends)->toBe([true, false])
        ->and($run->logs()->where('effect_key', $run->effectKey('b'))->value('reason_code'))->toBe('retried')
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->logs()->where('effect_key', $run->effectKey('b'))->count())->toBe(1)
        ->and($run->logs()->where('effect_key', $run->effectKey('a'))->count())->toBe(1)
        ->and(AuditLog::where('event', 'workflow.run_retried')->where('subject', $run->definition->public_id)->count())->toBe(1);
});

it('retries a failed mail of an automatic workflow as one draft and sends nothing', function () {
    Notification::fake();
    $run = retryRun();
    app(WorkflowActions::class)->register('message', MessageAction::class);
    $run->case->primaryContact()->update(['email' => 'lena@example.com']);
    $run->update(['status' => WorkflowRunStatus::Failed, 'current_node_id' => 'a']);
    $run->log('a', WorkflowStepResult::Failed, WorkflowReason::StepFailed);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post(retryUrl($run))->assertRedirect();

    $log = $run->logs()->where('effect_key', $run->effectKey('a'))->sole();
    expect(WorkflowDraft::query()->where('node_id', 'a')->count())->toBe(1)
        ->and($log->result)->toBe(WorkflowStepResult::Draft)
        ->and($log->reason_code)->toBe('retried')
        ->and($run->logs()->where('result', WorkflowStepResult::Sent)->count())->toBe(0);
    Notification::assertNothingSent();
});

it('refuses to retry a run that did not fail or whose step was interrupted', function () {
    $done = retryRun();
    $done->update(['status' => WorkflowRunStatus::Done]);
    $interrupted = retryRun();
    $interrupted->update(['status' => WorkflowRunStatus::Failed, 'current_node_id' => 'a']);
    $interrupted->log('a', WorkflowStepResult::Failed, WorkflowReason::Interrupted);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $this->post(retryUrl($done))->assertStatus(422);
    $this->post(retryUrl($interrupted))->assertStatus(422);

    expect(RetryRecordingAction::$nodes)->toBe([])
        ->and($interrupted->refresh()->status)->toBe(WorkflowRunStatus::Failed)
        ->and(AuditLog::where('event', 'workflow.run_retried')->count())->toBe(0);
});

it('does not retry through another workflow or for a manager', function () {
    $run = retryRun();
    $run->update(['status' => WorkflowRunStatus::Failed, 'current_node_id' => 'a']);
    $run->log('a', WorkflowStepResult::Failed, WorkflowReason::StepFailed);
    $other = runsWorkflow('Zwei');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/workflows/{$other->public_id}/laeufe/{$run->public_id}/wiederholen")
        ->assertNotFound();
    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->post(retryUrl($run))
        ->assertNotFound();

    expect(RetryRecordingAction::$nodes)->toBe([])
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Failed);
});
