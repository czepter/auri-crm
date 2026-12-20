<?php

use App\Automation\Models\WorkflowDefinition;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request as McpRequest;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    request()->headers->set('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageSettings)->create()));
});

/** @return array<string, mixed> */
function callWorkflowTool(string $name, array $arguments = []): array
{
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
    $response = app()->call([$tool, 'handle'], ['request' => new McpRequest($arguments)]);

    return json_decode((string) $response->content(), true) ?? ['error' => (string) $response->content()];
}

/** Template 1, inquiry: confirmation, a reply task due next day, one follow-up while the client stays silent. */
function inquiryTemplate(): array
{
    $mail = fn (string $id, string $subject, string $next) => ['id' => $id, 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => $subject, 'body' => 'Hallo {Vorname}', 'stop_on_reply' => true], 'next' => $next];

    return ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'confirm'],
        $mail('confirm', 'Deine Anfrage', 'task'),
        ['id' => 'task', 'type' => 'action', 'params' => ['kind' => 'task', 'title' => 'Antwort mit Angebot', 'due_in_days' => 1], 'next' => 'reply'],
        ['id' => 'reply', 'type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 1, 'unit' => 'days']], 'on_event' => 'answered', 'on_timeout' => 'follow'],
        ['id' => 'answered', 'type' => 'end', 'params' => []],
        $mail('follow', 'Kurz nachgefragt', 'end'),
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
}

it('creates template 1, validates, simulates and switches it to draft mode', function () {
    $broken = inquiryTemplate();
    unset($broken['nodes'][5]['next']);

    $created = callWorkflowTool('create_workflow', ['name' => 'Anfrage', 'graph' => $broken]);
    $id = $created['data']['id'];
    expect($created['data']['draft']['errors'][0]['nodeId'])->toBe('follow');

    expect(callWorkflowTool('validate_workflow', ['workflow' => $id, 'graph' => inquiryTemplate()])['data']['valid'])->toBeTrue();

    $saved = callWorkflowTool('save_workflow_draft', [
        'workflow' => $id,
        'graph' => inquiryTemplate(),
        'expected_revision' => $created['data']['draft']['revision'],
    ]);
    expect($saved['data']['draft']['errors'])->toBe([]);

    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $simulation = callWorkflowTool('simulate_workflow', ['workflow' => $id, 'case' => $case->public_id]);
    expect(array_column($simulation['data']['steps'], 'nodeId'))->toBe(['start', 'confirm', 'task', 'reply', 'follow', 'end']);

    callWorkflowTool('publish_workflow', ['workflow' => $id]);
    expect(callWorkflowTool('set_workflow_mode', ['workflow' => $id, 'mode' => 'draft'])['data']['mode'])->toBe('draft')
        ->and(WorkflowDefinition::query()->where('public_id', $id)->value('mode')->value)->toBe('draft')
        ->and(AuditLog::query()->where('subject', $id)->get()->every(fn (AuditLog $log) => $log->context['via'] === 'agent'))->toBeTrue();
});

it('keeps automatic mode and lifting the pause away from agents', function () {
    $id = callWorkflowTool('create_workflow', ['name' => 'Anfrage', 'graph' => inquiryTemplate()])['data']['id'];
    callWorkflowTool('publish_workflow', ['workflow' => $id]);

    $tool = collect(CrmServer::definitions())->firstWhere('name', 'set_workflow_mode');
    expect(json_encode((new ApiTool($tool))->toArray()))->not->toContain('automatic')
        ->and(callWorkflowTool('set_workflow_mode', ['workflow' => $id, 'mode' => 'automatic'])['error'])->toContain('403')
        ->and(collect(CrmServer::definitions())->pluck('name'))->not->toContain('resume_workflows');

    callWorkflowTool('set_workflow_mode', ['workflow' => $id, 'mode' => 'paused']);
    expect(callWorkflowTool('set_workflow_mode', ['workflow' => $id, 'mode' => 'draft'])['error'])->toContain('403');

    expect(callWorkflowTool('pause_all_workflows')['data']['paused'])->toBeTrue();
});

it('names the agent in the audit log', function () {
    callWorkflowTool('create_workflow', ['name' => 'Anfrage']);

    useSurface(Surface::ADMIN);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/protokoll?ereignis=workflow.created')
        ->assertInertia(fn ($page) => $page->where('entries.0.actor', 'Agent'));
});
