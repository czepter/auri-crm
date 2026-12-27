<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowGraphCheck;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Integration\Models\ApiToken;
use App\Models\WorkflowEvent;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
});

it('rejects malformed node params across trigger, branch, wait and action in WorkflowGraphCheck', function (array $nodes, string $expectedCode) {
    $errors = app(WorkflowGraphCheck::class)->errors(['schema_version' => 1, 'nodes' => $nodes]);

    expect($errors)->not->toBeEmpty()
        ->and(array_column($errors, 'code'))->toContain($expectedCode);
})->with([
    'trigger missing filters' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received'], 'next' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'field_required'],
    'trigger invalid event' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'bogus_event', 'filters' => []], 'next' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'invalid_shape'],
    'branch missing rules' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'b'],
        ['id' => 'b', 'type' => 'branch', 'params' => ['match' => 'all'], 'then' => 'e', 'else' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'field_required'],
    'branch unknown condition' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'b'],
        ['id' => 'b', 'type' => 'branch', 'params' => ['match' => 'all', 'rules' => [['condition' => 'nonexistent', 'is' => true]]], 'then' => 'e', 'else' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'condition_unknown'],
    'wait invalid mode' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
        ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'forever'], 'next' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'invalid_shape'],
    'wait event missing timeout' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
        ['id' => 'w', 'type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied'], 'on_event' => 'e', 'on_timeout' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'wait_limit_missing'],
    'action unknown kind' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
        ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'launch_missiles'], 'next' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'action_unknown'],
    'action task missing title' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
        ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'task', 'due_in_days' => 2], 'next' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'field_required'],
    'wait with empty object params' => [[
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'w'],
        ['id' => 'w', 'type' => 'wait', 'params' => new stdClass, 'next' => 'e'],
        ['id' => 'e', 'type' => 'end', 'params' => []],
    ], 'field_required'],
]);

it('refuses to publish malformed node params with 422 on both editor and api publish endpoints', function () {
    $badGraph = ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'act'],
        ['id' => 'act', 'type' => 'action', 'params' => ['kind' => 'task'], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];

    $definition = WorkflowDefinition::create(['key' => 'broken-publish', 'name' => 'Broken', 'mode' => WorkflowMode::Off]);
    $draft = app(SaveWorkflowDraft::class)($definition, $badGraph);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$definition->public_id}/veroeffentlichen", [
            'mode' => 'draft',
            'expected_revision' => $draft->fresh()->revision(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('graph');

    expect($definition->versions()->where('status', WorkflowVersionStatus::Published)->exists())->toBeFalse();

    useSurface(Surface::API);
    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageSettings)->create());

    $this->withHeader('Authorization', "Bearer {$token}")
        ->withHeader('Idempotency-Key', 'publish-bad-graph')
        ->postJson("/api/workflows/{$definition->public_id}/publish")
        ->assertStatus(422);

    expect($definition->versions()->where('status', WorkflowVersionStatus::Published)->exists())->toBeFalse();
});

it('isolates a broken workflow trigger during DeliverWorkflowEvent so healthy workflows still run', function () {
    Exceptions::fake();

    $broken = WorkflowDefinition::create(['key' => 'broken-trigger', 'name' => 'Defekt', 'mode' => WorkflowMode::Draft]);
    $broken->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received'], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);

    $healthy = WorkflowDefinition::create(['key' => 'healthy-trigger', 'name' => 'Gesund', 'mode' => WorkflowMode::Draft]);
    $healthy->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'note'],
            ['id' => 'note', 'type' => 'action', 'params' => ['kind' => 'note', 'text' => 'Angekommen'], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);

    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    $event = WorkflowEvent::create([
        'type' => WorkflowEventType::InquiryReceived,
        'case_id' => $case->id,
        'payload' => [],
        'occurred_at' => now(),
    ]);

    app(DeliverWorkflowEvent::class)($event);

    expect($event->fresh()->dispatched_at)->not->toBeNull()
        ->and($healthy->runs()->sole()->status)->toBe(WorkflowRunStatus::Done)
        ->and($broken->runs()->sole()->status)->toBe(WorkflowRunStatus::Failed)
        ->and($broken->refresh()->consecutive_failures)->toBe(1);

    Exceptions::assertReported(ErrorException::class);
});

it('fails the run and releases the lease cleanly if pre-handler node evaluation throws in AdvanceWorkflowRun', function () {
    Exceptions::fake();

    $definition = WorkflowDefinition::create(['key' => 'broken-branch', 'name' => 'Kaputter Zweig', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'b'],
            ['id' => 'b', 'type' => 'branch', 'params' => [], 'then' => 'end', 'else' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
    ]);

    $case = ClientCase::factory()->create();
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'broken-branch:1',
    ]);

    $finished = app(AdvanceWorkflowRun::class)($run);

    expect($finished->status)->toBe(WorkflowRunStatus::Failed)
        ->and($finished->lease_owner)->toBeNull()
        ->and($finished->leased_until)->toBeNull()
        ->and($finished->logs()->sole()->reason_code)->toBe(WorkflowReason::StepFailed->value)
        ->and($definition->refresh()->consecutive_failures)->toBe(1);

    Exceptions::assertReported(Error::class);
});
