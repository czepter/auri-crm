<?php

use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function editorGraph(string $text): array
{
    return ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'note'],
        ['id' => 'note', 'type' => 'action', 'params' => ['kind' => 'note', 'text' => $text], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
}

function publishedWorkflow(): WorkflowDefinition
{
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $workflow->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => editorGraph('Live'),
        'validated_at' => now(),
        'published_at' => now(),
    ]);

    return $workflow;
}

it('shows the owner the published graph until a draft exists', function () {
    $workflow = publishedWorkflow();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/einstellungen/workflows/{$workflow->public_id}")
        ->assertInertia(fn ($page) => $page
            ->component('Settings/WorkflowEditor')
            ->where('workflow.name', 'Anfrage')
            ->where('workflow.publishedVersion', 1)
            ->where('workflow.draftVersion', null)
            ->where('workflow.revision', null)
            ->where('workflow.graph.nodes.1.params.text', 'Live')
            ->where('studio.channels', ['mail'])
            ->where('studio.sampleCase', null));
});

it('hides the editor from everyone but the owner', function (StaffRole $role) {
    $workflow = publishedWorkflow();
    $staff = staffMember($role);

    $this->actingAs($staff, 'staff')->get("/einstellungen/workflows/{$workflow->public_id}")->assertNotFound();
    $this->actingAs($staff, 'staff')->put("/einstellungen/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('x'), 'expected_revision' => null])->assertNotFound();

    expect($workflow->versions()->count())->toBe(1);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('saves a draft next to the published version, then updates it by revision', function () {
    $workflow = publishedWorkflow();
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->put("/einstellungen/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Entwurf'), 'expected_revision' => null])
        ->assertRedirect()->assertSessionHasNoErrors();

    $draft = $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->firstOrFail();
    expect($draft->version)->toBe(2)
        ->and($workflow->published->graph['nodes'][1]['params']['text'])->toBe('Live')
        ->and(AuditLog::where('event', 'workflow.draft_saved')->where('subject', $workflow->public_id)->count())->toBe(1);

    $this->actingAs($owner, 'staff')->get("/einstellungen/workflows/{$workflow->public_id}")
        ->assertInertia(fn ($page) => $page->where('workflow.revision', $draft->revision())->where('workflow.graph.nodes.1.params.text', 'Entwurf'));

    $this->actingAs($owner, 'staff')->put("/einstellungen/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Neu'), 'expected_revision' => $draft->revision()])
        ->assertSessionHasNoErrors();

    expect($draft->refresh()->graph['nodes'][1]['params']['text'])->toBe('Neu')
        ->and($workflow->versions()->count())->toBe(2);
});

it('refuses a save on a stale revision', function () {
    $workflow = publishedWorkflow();
    $owner = staffMember(StaffRole::Admin);
    $this->actingAs($owner, 'staff')->put("/einstellungen/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Eins'), 'expected_revision' => null]);

    $this->actingAs($owner, 'staff')->put("/einstellungen/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Zwei'), 'expected_revision' => 'veraltet'])
        ->assertSessionHasErrors('graph');
    $this->actingAs($owner, 'staff')->put("/einstellungen/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Zwei'), 'expected_revision' => null])
        ->assertSessionHasErrors('graph');

    expect($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->firstOrFail()->graph['nodes'][1]['params']['text'])->toBe('Eins');
});

it('fills a message with the latest case and lists what stays empty', function () {
    $workflow = publishedWorkflow();
    ClientCase::factory()->create(['name' => 'Alt']);
    $case = ClientCase::factory()->create(['name' => 'Hochzeit Meier']);
    $case->attachContact(Contact::factory()->create(['name' => 'Anna Meier']), CaseContactRole::Primary);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/vorschau", ['subject' => 'Hallo {Vorname}', 'body' => 'Termin {Wunschtermin}'])
        ->assertOk()
        ->assertExactJson([
            'case' => ['id' => $case->public_id, 'label' => 'Hochzeit Meier'],
            'subject' => 'Hallo Anna',
            'body' => 'Termin {Wunschtermin}',
            'missing' => ['Wunschtermin'],
        ]);
});

it('previews nothing without a case', function () {
    $workflow = publishedWorkflow();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/vorschau", ['body' => 'Hallo'])
        ->assertUnprocessable();
});

it('hides the preview from everyone but the owner', function (StaffRole $role) {
    $workflow = publishedWorkflow();
    ClientCase::factory()->create();

    $this->actingAs(staffMember($role), 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/vorschau", ['body' => 'Hallo'])
        ->assertNotFound();
})->with([StaffRole::Manager, StaffRole::Contributor]);
