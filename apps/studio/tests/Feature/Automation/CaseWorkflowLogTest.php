<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\StopWorkflowRun;
use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\AutomationTriggerType;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    StudioSettings::current()->forceFill(['client_register' => 'informal'])->save();
    StudioSettings::forgetCurrent();

    $this->owner = staffMember(StaffRole::Admin);
    $this->case = ClientCase::factory()->create();
    $this->case->attachContact(Contact::factory()->create(['email' => 'anna@example.de']), CaseContactRole::Primary);
});

function cwlRun(ClientCase $case, WorkflowMode $mode): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => $mode]);
    $version = $definition->versions()->create([
        'version' => 3,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
            ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Danke.', 'stop_on_reply' => false], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 4, 'unit' => 'days'], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);

    return WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]);
}

it('lists every step of the case with result, channel, reason and the draft to review', function () {
    $run = app(AdvanceWorkflowRun::class)(cwlRun($this->case, WorkflowMode::Draft));
    app(StopWorkflowRun::class)($run->fresh(), WorkflowReason::CustomerReplied);

    $draft = WorkflowDraft::query()->sole();

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page
            ->component('Projects/Workflows')
            ->has('entries', 2)
            ->where('entries.0.result', 'stopped')
            ->where('entries.0.reason', 'Kunde hat geantwortet')
            ->where('entries.1.result', 'draft')
            ->where('entries.1.kind', 'message')
            ->where('entries.1.channel', 'mail')
            ->where('entries.1.version', 3)
            ->where('entries.1.draftId', $draft->public_id)
            ->where('header.tabs', fn ($tabs) => collect($tabs)->firstWhere('key', 'workflows')['count'] === 2));
});

it('tells an empty log of a studio with every workflow off from one still waiting', function () {
    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page->has('entries', 0)->where('workflowsOn', false)->where('paused', false));

    WorkflowDefinition::create(['key' => 'an', 'name' => 'Anfrage', 'mode' => WorkflowMode::Draft]);

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page->where('workflowsOn', true));
});

it('keeps the log from staff who cannot see the case', function () {
    $this->actingAs(staffMember(StaffRole::Contributor), 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertForbidden();
});

it('names the workflow step each entry and planned item comes from, placeholders filled', function () {
    $this->case->update(['name' => 'Hochzeit Meier']);
    $this->case->primaryContact()->update(['name' => 'Anna Meier']);
    $definition = WorkflowDefinition::create(['key' => 'vorbereitung', 'name' => 'Vorbereitung', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 4, 'unit' => 'days'], 'next' => 'a'],
            ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'task', 'title' => 'Packliste {Projekt}', 'due_in_days' => 0], 'next' => 'm'],
            ['id' => 'm', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo {Vorname}', 'body' => 'Danke.', 'stop_on_reply' => false], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);
    $run = fn (string $key, string $node, WorkflowRunStatus $status) => WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $this->case->id,
        'status' => $status,
        'current_node_id' => $node,
        'wake_at' => now()->addDay(),
        'dedupe_key' => $key,
    ]);

    $own = $run('inquiry_received:2', 'a', WorkflowRunStatus::Stopped);
    $own->log('a', WorkflowStepResult::Sent);
    $own->log('m', WorkflowStepResult::Sent);
    $run('legacy:abc', 'w', WorkflowRunStatus::Waiting)->log('a', WorkflowStepResult::Skipped);
    AutomationRun::create(['idempotency_key' => 'r1', 'anchorable_type' => $this->case->getMorphClass(), 'anchorable_id' => $this->case->id, 'fired_at' => now(), 'status' => AutomationRunStatus::Sent, 'subject' => 'Bis bald']);

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page
            ->where('entries', fn ($entries) => collect($entries)->where('step', 'Packliste Hochzeit Meier')->where('takenOver', false)->count() === 1
                && collect($entries)->where('step', 'Hallo Anna')->count() === 1
                && collect($entries)->where('takenOver', true)->count() === 1
                && collect($entries)->where('source', 'reminder')->where('step', 'Bis bald')->count() === 1)
            ->where('planned.0.step', 'Packliste Hochzeit Meier')
            ->where('planned.0.takenOver', true));
});

it('plans the next step that is switched on and shows its title in full', function () {
    $title = 'Gestaltung der Einladungskarten und Menükarten mit Anna und Ben besprechen';
    $definition = WorkflowDefinition::create(['key' => 'karten', 'name' => 'Karten', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 4, 'unit' => 'days'], 'next' => 'off'],
            ['id' => 'off', 'type' => 'action', 'params' => ['kind' => 'task', 'title' => 'Ausgeschaltet', 'due_in_days' => 0, 'off' => true], 'next' => 'on'],
            ['id' => 'on', 'type' => 'action', 'params' => ['kind' => 'task', 'title' => $title, 'due_in_days' => 0], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);
    WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $this->case->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'w',
        'wake_at' => now()->addDay(),
        'dedupe_key' => 'inquiry_received:3',
    ]);

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page->where('planned.0.step', $title));
});

it('hands the wait params of a stopped wait step to the log, a recurring date resolved to the yearly date', function () {
    $definition = WorkflowDefinition::create(['key' => 'jahrestag', 'name' => 'Hochzeitstag', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'yearly', 'anchor' => 'wedding_date', 'filters' => []], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'relative_date', 'amount' => 7, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'recurring_date'], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $this->case->id,
        'status' => WorkflowRunStatus::Stopped,
        'current_node_id' => 'w',
        'dedupe_key' => 'yearly:1',
    ]);
    $run->log('w', WorkflowStepResult::Stopped, WorkflowReason::AnchorMissing);

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page
            ->where('entries.0.reasonCode', 'anchor_missing')
            ->where('entries.0.wait.anchor', 'wedding_date')
            ->where('entries.0.wait.amount', 7));
});

it('names the wait a run sits in when a branch follows it', function () {
    $definition = WorkflowDefinition::create(['key' => 'buchung', 'name' => 'Buchung', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'case_booked', 'filters' => []], 'next' => 'w'],
            ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'relative_date', 'amount' => 6, 'unit' => 'months', 'direction' => 'before', 'anchor' => 'shoot_date'], 'next' => 'b'],
            ['id' => 'b', 'type' => 'branch', 'params' => ['match' => 'all', 'rules' => [['condition' => 'contact_within_days', 'days' => 30, 'is' => true]]], 'then' => 'end', 'else' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);
    WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $this->case->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'w',
        'wake_at' => now()->addDay(),
        'dedupe_key' => 'case_booked:1',
    ]);

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page->where('planned.0.step', null)->where('planned.0.wait.anchor', 'shoot_date'));
});

it('shows what a removed rule sent as such', function () {
    $rule = AutomationRule::create(['name' => 'Alt', 'trigger_type' => AutomationTriggerType::DateOffset, 'action' => AutomationAction::MailDraft, 'notification_subject' => 'Nachfassen', 'notification_body' => 'Hallo']);
    AutomationRun::query()->forceCreate(['automation_rule_id' => $rule->id, 'anchorable_type' => $this->case->getMorphClass(), 'anchorable_id' => $this->case->id, 'idempotency_key' => 'alt', 'fired_at' => now(), 'status' => AutomationRunStatus::Sent]);

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$this->case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page->where('entries.0.workflow', 'Regel'));
});
