<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Models\ClientCase;
use App\Enums\Capability;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageSettings)->create()));
});

function noteGraph(string $text = 'Anfrage prüfen'): array
{
    return ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'note'],
        ['id' => 'note', 'type' => 'action', 'params' => ['kind' => 'note', 'text' => $text], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
}

function brokenGraph(): array
{
    $graph = noteGraph();
    unset($graph['nodes'][1]['next']);

    return $graph;
}

function workflowWrite(string $method, string $uri, array $body = []): TestResponse
{
    return test()->withHeader('Idempotency-Key', uniqid('wf-', true))->json($method, $uri, $body);
}

it('creates, saves an invalid draft, refuses to publish it, then publishes a valid one', function () {
    $id = workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage', 'graph' => brokenGraph()])
        ->assertCreated()
        ->assertJsonPath('data.key', 'anfrage')
        ->assertJsonPath('data.mode', 'off')
        ->assertJsonPath('data.draft.version', 1)
        ->assertJsonPath('data.draft.errors.0.nodeId', 'note')
        ->assertJsonPath('data.draft.errors.0.code', 'path_not_ending')
        ->json('data.id');

    workflowWrite('POST', "/api/workflows/{$id}/publish")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.nodeId', 'note');

    $this->postJson("/api/workflows/{$id}/validate", ['graph' => noteGraph()])
        ->assertOk()
        ->assertJsonPath('data.valid', true);

    $revision = $this->getJson("/api/workflows/{$id}")->json('data.draft.revision');

    workflowWrite('PUT', "/api/workflows/{$id}/draft", ['graph' => noteGraph(), 'expected_revision' => $revision])
        ->assertOk()
        ->assertJsonPath('data.draft.errors', []);

    workflowWrite('POST', "/api/workflows/{$id}/publish")
        ->assertOk()
        ->assertJsonPath('data.published.version', 1)
        ->assertJsonPath('data.draft', null);

    $this->getJson('/api/workflows')->assertOk()->assertJsonPath('data.0.publishedVersion', 1);

    expect(AuditLog::query()->where('subject', $id)->pluck('event')->all())
        ->toContain('workflow.created', 'workflow.draft_saved', 'workflow.published')
        ->and(AuditLog::query()->where('event', 'workflow.published')->value('context')['via'])->toBe('agent');
});

it('refuses a draft save against a revision that is no longer current', function () {
    $id = workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage', 'graph' => noteGraph()])->json('data.id');
    $stale = $this->getJson("/api/workflows/{$id}")->json('data.draft.revision');

    workflowWrite('PUT', "/api/workflows/{$id}/draft", ['graph' => noteGraph('Erste Fassung'), 'expected_revision' => $stale])->assertOk();
    workflowWrite('PUT', "/api/workflows/{$id}/draft", ['graph' => noteGraph('Zweite Fassung'), 'expected_revision' => $stale])->assertConflict();
    workflowWrite('PUT', "/api/workflows/{$id}/draft", ['graph' => noteGraph('Zweite Fassung'), 'expected_revision' => null])->assertConflict();

    expect($this->getJson("/api/workflows/{$id}")->json('data.draft.graph.nodes.1.params.text'))->toBe('Erste Fassung');
});

it('lets a token set draft and off but never automatic or paused', function () {
    $id = workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage', 'graph' => noteGraph()])->json('data.id');

    workflowWrite('PATCH', "/api/workflows/{$id}/mode", ['mode' => 'draft'])->assertUnprocessable();
    workflowWrite('POST', "/api/workflows/{$id}/publish")->assertOk();

    workflowWrite('PATCH', "/api/workflows/{$id}/mode", ['mode' => 'automatic'])->assertForbidden();
    workflowWrite('PATCH', "/api/workflows/{$id}/mode", ['mode' => 'draft'])->assertOk()->assertJsonPath('data.mode', 'draft');
    workflowWrite('PATCH', "/api/workflows/{$id}/mode", ['mode' => 'paused'])->assertUnprocessable();
    workflowWrite('PATCH', "/api/workflows/{$id}/mode", ['mode' => 'off'])->assertOk()->assertJsonPath('data.mode', 'off');

    expect(AuditLog::query()->where('event', 'workflow.mode_changed')->count())->toBe(2);
});

it('publishes an automatic workflow only after a token set it to draft', function () {
    $id = workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage', 'graph' => noteGraph('Live')])->json('data.id');
    workflowWrite('POST', "/api/workflows/{$id}/publish")->assertOk();
    WorkflowDefinition::query()->where('public_id', $id)->update(['mode' => WorkflowMode::Automatic]);

    workflowWrite('PUT', "/api/workflows/{$id}/draft", ['graph' => noteGraph('Neu'), 'expected_revision' => null])->assertOk();
    workflowWrite('POST', "/api/workflows/{$id}/publish")->assertForbidden();

    $this->getJson("/api/workflows/{$id}")
        ->assertJsonPath('data.mode', 'automatic')
        ->assertJsonPath('data.published.version', 1)
        ->assertJsonPath('data.published.graph.nodes.1.params.text', 'Live')
        ->assertJsonPath('data.draft.graph.nodes.1.params.text', 'Neu');

    workflowWrite('PATCH', "/api/workflows/{$id}/mode", ['mode' => 'draft'])->assertOk();
    workflowWrite('POST', "/api/workflows/{$id}/publish")
        ->assertOk()
        ->assertJsonPath('data.mode', 'draft')
        ->assertJsonPath('data.published.graph.nodes.1.params.text', 'Neu');
});

it('lets a token pause every workflow but not lift the pause', function () {
    workflowWrite('PATCH', '/api/workflows/pause', ['paused' => false])->assertForbidden();
    workflowWrite('PATCH', '/api/workflows/pause', ['paused' => true])->assertOk()->assertJsonPath('data.paused', true);

    StudioSettings::forgetCurrent();
    expect(StudioSettings::current()->workflows_paused)->toBeTrue();
});

it('refuses a token without the settings scope', function () {
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageLeads)->create()));

    $this->getJson('/api/workflows')->assertForbidden();
    workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage'])->assertForbidden();
});

it('never shows another studio its workflows or runs', function () {
    $own = WorkflowDefinition::create(['key' => 'eigen', 'name' => 'Eigen']);
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $foreign = WorkflowDefinition::create(['key' => 'fremd', 'name' => 'Fremd']);
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-000000000001']);

    $this->getJson('/api/workflows')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->public_id);
    $this->getJson("/api/workflows/{$foreign->public_id}")->assertNotFound();
    workflowWrite('PUT', "/api/workflows/{$foreign->public_id}/draft", ['graph' => noteGraph(), 'expected_revision' => null])->assertNotFound();
});

it('duplicates a workflow with its graph, switched off', function () {
    $id = workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage', 'graph' => noteGraph()])->json('data.id');

    workflowWrite('POST', "/api/workflows/{$id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('data.name', 'Anfrage (Kopie)')
        ->assertJsonPath('data.mode', 'off')
        ->assertJsonPath('data.draft.graph.nodes.1.params.text', 'Anfrage prüfen');
});

it('simulates the draft on a case and lists runs with their log', function () {
    $id = workflowWrite('POST', '/api/workflows', ['name' => 'Anfrage', 'graph' => noteGraph()])->json('data.id');
    $case = ClientCase::factory()->create();

    $this->postJson("/api/workflows/{$id}/simulate", ['case' => $case->public_id])
        ->assertOk()
        ->assertJsonPath('data.status', 'done')
        ->assertJsonPath('data.steps.1.nodeId', 'note');

    expect(WorkflowRun::count())->toBe(0);

    workflowWrite('POST', "/api/workflows/{$id}/publish")->assertOk();
    $definition = WorkflowDefinition::query()->where('public_id', $id)->firstOrFail();
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $definition->published->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Done,
        'current_node_id' => 'end',
        'dedupe_key' => 'test',
    ]);
    $run->log('note', WorkflowStepResult::Sent);

    $this->getJson("/api/workflows/{$id}/runs")->assertOk()->assertJsonPath('data.0.id', $run->public_id);
    $this->getJson("/api/cases/{$case->public_id}/workflow-runs")->assertOk()->assertJsonPath('data.0.version', 1);
    $this->getJson("/api/workflow-runs/{$run->public_id}")
        ->assertOk()
        ->assertJsonPath('data.log.0.nodeId', 'note')
        ->assertJsonPath('data.log.0.result', 'sent');
});

it('serves the graph schema with placeholders per action', function () {
    $this->getJson('/api/workflows/schema')
        ->assertOk()
        ->assertJsonPath('data.graph.properties.schema_version.const', 1)
        ->assertJsonPath('data.placeholders.notify_team', ['Fall-Link', 'Projekt', 'Projekttyp', 'Studio'])
        ->assertJsonPath('data.modes', array_column(WorkflowMode::cases(), 'value'));
});
