<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\Campaign;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowGraphCheck;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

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

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/workflows/{$workflow->public_id}")
        ->assertInertia(fn ($page) => $page
            ->component('Settings/WorkflowEditor')
            ->where('workflow.name', 'Anfrage')
            ->where('workflow.publishedVersion', 1)
            ->where('workflow.draftVersion', null)
            ->where('workflow.revision', $workflow->published->revision())
            ->where('workflow.graph.nodes.1.params.text', 'Live')
            ->where('studio.channels', ['mail'])
            ->where('studio.sampleCase', null));
});

it('hides the editor from everyone but the owner', function (StaffRole $role) {
    $workflow = publishedWorkflow();
    $staff = staffMember($role);

    $this->actingAs($staff, 'staff')->get("/workflows/{$workflow->public_id}")->assertNotFound();
    $this->actingAs($staff, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('x'), 'expected_revision' => null])->assertNotFound();

    expect($workflow->versions()->count())->toBe(1);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('saves a draft next to the published version, then updates it by revision', function () {
    $workflow = publishedWorkflow();
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Entwurf'), 'expected_revision' => $workflow->published->revision()])
        ->assertRedirect()->assertSessionHasNoErrors();

    $draft = $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->firstOrFail();
    expect($draft->version)->toBe(2)
        ->and($workflow->published->graph['nodes'][1]['params']['text'])->toBe('Live')
        ->and(AuditLog::where('event', 'workflow.draft_saved')->where('subject', $workflow->public_id)->count())->toBe(1);

    $this->actingAs($owner, 'staff')->get("/workflows/{$workflow->public_id}")
        ->assertInertia(fn ($page) => $page->where('workflow.revision', $draft->revision())->where('workflow.graph.nodes.1.params.text', 'Entwurf'));

    $this->actingAs($owner, 'staff')->putJson("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Neu'), 'expected_revision' => $draft->revision()])
        ->assertOk()
        ->assertExactJson(['revision' => $draft->refresh()->revision()]);

    expect($draft->refresh()->graph['nodes'][1]['params']['text'])->toBe('Neu')
        ->and($workflow->versions()->count())->toBe(2);
});

it('answers a JSON save on a stale revision with 409 and flashes nothing another tab could read', function () {
    $workflow = publishedWorkflow();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $live = $workflow->published->revision();
    $this->putJson("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Gewinner'), 'expected_revision' => $live])->assertOk();
    $session = session()->all();

    $this->putJson("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Verlierer'), 'expected_revision' => $live])
        ->assertStatus(409)
        ->assertExactJson(['message' => __('settings.workflow_stale')]);

    expect(session()->all())->toBe($session)
        ->and($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->sole()->graph['nodes'][1]['params']['text'])->toBe('Gewinner');
    $this->get("/workflows/{$workflow->public_id}")->assertInertia(fn ($page) => $page->where('errors', []));
});

it('answers a JSON save with an empty amount with 422 and its message', function () {
    $workflow = publishedWorkflow();
    $graph = editorGraph('x');
    $graph['nodes'][1] = ['id' => 'note', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => null, 'unit' => 'days'], 'next' => 'end'];

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->putJson("/workflows/{$workflow->public_id}/entwurf", ['graph' => $graph, 'expected_revision' => $workflow->published->revision()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['graph.nodes.1.params.amount' => 'Bitte eine Anzahl eingeben.']);

    expect($workflow->versions()->count())->toBe(1);
});

it('refuses a save on a stale revision', function () {
    $workflow = publishedWorkflow();
    $owner = staffMember(StaffRole::Admin);
    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Eins'), 'expected_revision' => $workflow->published->revision()]);

    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Zwei'), 'expected_revision' => 'veraltet'])
        ->assertSessionHasErrors('revision');
    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Zwei'), 'expected_revision' => null])
        ->assertSessionHasErrors('revision');

    expect($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->firstOrFail()->graph['nodes'][1]['params']['text'])->toBe('Eins');
});

it('fills a message with the latest case and lists what stays empty', function () {
    $workflow = publishedWorkflow();
    ClientCase::factory()->create(['name' => 'Alt']);
    $case = ClientCase::factory()->create(['name' => 'Hochzeit Meier']);
    $case->attachContact(Contact::factory()->create(['name' => 'Anna Meier']), CaseContactRole::Primary);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/vorschau", ['subject' => 'Hallo {Vorname}', 'body' => 'Termin {Wunschtermin}'])
        ->assertOk()
        ->assertExactJson([
            'case' => ['id' => $case->public_id, 'label' => 'Hochzeit Meier'],
            'subject' => 'Hallo Anna',
            'body' => "Guten Tag Anna Meier,\n\nTermin {Wunschtermin}\n\nFreundliche Grüße",
            'missing' => ['Wunschtermin'],
        ]);
});

it('previews nothing without a case', function () {
    $workflow = publishedWorkflow();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/vorschau", ['body' => 'Hallo'])
        ->assertUnprocessable();
});

it('hides the preview from everyone but the owner', function (StaffRole $role) {
    $workflow = publishedWorkflow();
    ClientCase::factory()->create();

    $this->actingAs(staffMember($role), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/vorschau", ['body' => 'Hallo'])
        ->assertNotFound();
})->with([StaffRole::Manager, StaffRole::Contributor]);

function editorDraft(WorkflowDefinition $workflow, ?array $graph = null): WorkflowVersion
{
    return $workflow->versions()->create([
        'version' => (int) $workflow->versions()->max('version') + 1,
        'status' => WorkflowVersionStatus::Draft,
        'graph' => $graph ?? editorGraph('Neu'),
    ]);
}

function editorRun(WorkflowDefinition $workflow, WorkflowVersion $version, WorkflowRunStatus $status, string $key): void
{
    WorkflowRun::create([
        'workflow_definition_id' => $workflow->id,
        'workflow_version_id' => $version->id,
        'case_id' => ClientCase::factory()->create()->id,
        'status' => $status,
        'current_node_id' => 'start',
        'dedupe_key' => $key,
    ]);
}

it('lists every version with the runs still open on it', function () {
    $workflow = publishedWorkflow();
    $first = $workflow->published;
    editorRun($workflow, $first, WorkflowRunStatus::Waiting, 'a');
    editorRun($workflow, $first, WorkflowRunStatus::Running, 'b');
    editorRun($workflow, $first, WorkflowRunStatus::Done, 'c');
    editorDraft($workflow);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/workflows/{$workflow->public_id}")
        ->assertInertia(fn ($page) => $page
            ->where('versions.0', ['version' => 2, 'status' => 'draft', 'publishedAt' => null, 'runningCount' => 0, 'restoredFrom' => null])
            ->where('versions.1.version', 1)
            ->where('versions.1.status', 'published')
            ->where('versions.1.runningCount', 2)
            ->where('autoSend', false));
});

it('publishes the draft, archives the previous version and sets the mode', function () {
    $workflow = publishedWorkflow();
    $first = $workflow->published;
    editorRun($workflow, $first, WorkflowRunStatus::Waiting, 'a');
    $draft = editorDraft($workflow);
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $draft->fresh()->revision()])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($draft->refresh()->status)->toBe(WorkflowVersionStatus::Published)
        ->and($first->refresh()->status)->toBe(WorkflowVersionStatus::Archived)
        ->and($workflow->refresh()->mode)->toBe(WorkflowMode::Draft)
        ->and(AuditLog::where('event', 'workflow.published')->where('subject', $workflow->public_id)->count())->toBe(1);
});

it('refuses to publish an invalid graph and changes nothing', function () {
    $workflow = publishedWorkflow();
    $graph = editorGraph('Kreis');
    $graph['nodes'][1]['next'] = 'start';
    $draft = editorDraft($workflow, $graph);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $draft->fresh()->revision()])
        ->assertSessionHasErrors('graph');

    expect($draft->refresh()->status)->toBe(WorkflowVersionStatus::Draft)
        ->and($workflow->published->version)->toBe(1)
        ->and($workflow->refresh()->mode)->toBe(WorkflowMode::Off);
});

it('publishes as automatic only while automatic sending is allowed', function () {
    $workflow = publishedWorkflow();
    $draft = editorDraft($workflow);
    $owner = staffMember(StaffRole::Admin);
    config(['automation.workflow_auto_send' => false]);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'automatic', 'expected_revision' => $draft->fresh()->revision()])
        ->assertSessionHasErrors('mode');

    expect($draft->refresh()->status)->toBe(WorkflowVersionStatus::Draft)
        ->and($workflow->refresh()->mode)->toBe(WorkflowMode::Off);

    config(['automation.workflow_auto_send' => true]);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'automatic', 'expected_revision' => $draft->fresh()->revision()])
        ->assertSessionHasNoErrors();

    expect($workflow->refresh()->mode)->toBe(WorkflowMode::Automatic);
});

it('lets the owner publish a new version of an automatic workflow', function () {
    $workflow = publishedWorkflow();
    $workflow->update(['mode' => WorkflowMode::Automatic]);
    $draft = editorDraft($workflow);
    config(['automation.workflow_auto_send' => true]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'automatic', 'expected_revision' => $draft->fresh()->revision()])
        ->assertSessionHasNoErrors();

    expect($draft->refresh()->status)->toBe(WorkflowVersionStatus::Published)
        ->and($workflow->refresh()->mode)->toBe(WorkflowMode::Automatic);
});

it('refuses a tab based on a version that is no longer live, without a draft on either side', function (bool $restore) {
    $workflow = publishedWorkflow();
    $owner = staffMember(StaffRole::Admin);
    $editor = fn () => $this->actingAs($owner, 'staff')->get("/workflows/{$workflow->public_id}")->inertiaProps('workflow');
    $stale = $editor()['revision'];

    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Aus Tab 1'), 'expected_revision' => $stale])
        ->assertSessionHasNoErrors();
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $editor()['revision']])
        ->assertSessionHasNoErrors();
    if ($restore) {
        $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/1/wiederherstellen", ['expected_revision' => $editor()['revision']])->assertSessionHasNoErrors();
        $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $editor()['revision']])->assertSessionHasNoErrors();
    }
    $live = $workflow->refresh()->published;

    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => editorGraph('Aus Tab 2'), 'expected_revision' => $stale])
        ->assertSessionHasErrors('revision');
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $stale])
        ->assertSessionHasErrors('revision');

    expect($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->exists())->toBeFalse()
        ->and($workflow->refresh()->published->is($live))->toBeTrue()
        ->and($workflow->mode)->toBe(WorkflowMode::Draft);
})->with(['after a publish' => false, 'after a restore' => true]);

it('still refuses to publish without a draft', function () {
    $workflow = publishedWorkflow();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $workflow->published->revision()])
        ->assertSessionHasErrors('version');

    expect($workflow->refresh()->published->version)->toBe(1);
});

it('refuses to publish a draft the editor does not show and changes nothing', function () {
    $workflow = publishedWorkflow();
    $draft = editorDraft($workflow);
    $shown = $draft->fresh()->revision();
    $draft->update(['graph' => editorGraph('Aus dem anderen Tab')]);

    foreach ([$shown, null] as $revision) {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $revision])
            ->assertSessionHasErrors('revision');
    }

    expect($draft->refresh()->status)->toBe(WorkflowVersionStatus::Draft)
        ->and($draft->graph['nodes'][1]['params']['text'])->toBe('Aus dem anderen Tab')
        ->and($workflow->published->version)->toBe(1)
        ->and($workflow->refresh()->mode)->toBe(WorkflowMode::Off);
});

it('discards the draft and nothing else', function () {
    $workflow = publishedWorkflow();
    $draft = editorDraft($workflow);
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->delete("/workflows/{$workflow->public_id}/entwurf", ['expected_revision' => $workflow->baseRevision()])->assertRedirect()->assertSessionHasNoErrors();

    expect($draft->fresh())->toBeNull()
        ->and($workflow->versions()->count())->toBe(1)
        ->and($workflow->published)->not->toBeNull();

    $this->actingAs($owner, 'staff')->delete("/workflows/{$workflow->public_id}/entwurf", ['expected_revision' => $workflow->baseRevision()])->assertRedirect()->assertSessionHasNoErrors();

    expect($workflow->versions()->count())->toBe(1);
});

it('plays the editor graph through on the latest case without sending', function () {
    Mail::fake();
    Notification::fake();
    $workflow = publishedWorkflow();
    $case = ClientCase::factory()->create(['name' => 'Hochzeit Meier']);
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/testlauf", ['graph' => editorGraph('Probe')])
        ->assertOk()
        ->assertJsonPath('case.label', 'Hochzeit Meier')
        ->assertJsonPath('steps.0.nodeId', 'start')
        ->assertJsonPath('steps.1.nodeId', 'note')
        ->assertJsonPath('steps.2.nodeId', 'end');

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    expect($workflow->versions()->count())->toBe(1)
        ->and($workflow->runs()->count())->toBe(0);
});

it('runs the test on the chosen case and names the dates it lacks', function () {
    $workflow = publishedWorkflow();
    $chosen = ClientCase::factory()->create(['name' => 'Familie Roth']);
    ClientCase::factory()->create();
    $wait = fn (string $id, string $anchor, string $next) => ['id' => $id, 'type' => 'wait', 'params' => ['kind' => 'relative_date', 'amount' => 6, 'unit' => 'weeks', 'direction' => 'before', 'anchor' => $anchor, 'time' => '09:00'], 'next' => $next];
    $graph = editorGraph('Probe');
    $graph['nodes'][0]['next'] = 'shoot';
    array_splice($graph['nodes'], 1, 0, [$wait('shoot', 'shoot_date', 'campaign'), $wait('campaign', 'campaign_date', 'note')]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $chosen->public_id])
        ->assertOk()
        ->assertJsonPath('case.label', 'Familie Roth')
        ->assertJsonPath('missing', ['shoot_date', 'campaign_date'])
        ->assertJsonPath('unsupported', []);
});

it('runs the seasonal template to its task on the next campaign date', function () {
    $workflow = publishedWorkflow();
    $case = ClientCase::factory()->create();
    $graph = json_decode(file_get_contents(base_path('resources/workflows/13-saison-und-aktionen.json')), true)['graph'];
    $run = fn () => $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $case->public_id])
        ->assertOk();

    $run()->assertJsonPath('missing', ['campaign_date']);

    Campaign::create(['name' => 'Minisessions', 'date' => now()->addMonths(3)->toDateString()]);

    $run()->assertJsonPath('missing', [])->assertJsonPath('unsupported', [])
        ->assertJsonPath('steps.2.nodeId', 'kundenliste');
});

it('names what each test step lacks', function () {
    $workflow = publishedWorkflow();
    $case = ClientCase::factory()->create();
    $graph = ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'bogen'],
        ['id' => 'bogen', 'type' => 'action', 'params' => ['kind' => 'release_questionnaire'], 'next' => 'shoot'],
        ['id' => 'shoot', 'type' => 'wait', 'params' => ['kind' => 'relative_date', 'amount' => 6, 'unit' => 'weeks', 'direction' => 'before', 'anchor' => 'shoot_date', 'time' => '09:00'], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $case->public_id])
        ->assertOk()
        ->assertJsonPath('steps.1.facts', ['Fragebogen'])
        ->assertJsonPath('steps.2.anchor', 'shoot_date');
});

it('refuses a test run of an invalid graph', function () {
    $workflow = publishedWorkflow();
    ClientCase::factory()->create();
    $graph = editorGraph('Kreis');
    $graph['nodes'][1]['next'] = 'start';

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph])
        ->assertUnprocessable()
        ->assertJsonFragment(['code' => 'cycle']);
});

it('hides publishing, discarding and the test run from everyone but the owner', function (StaffRole $role) {
    $workflow = publishedWorkflow();
    $draft = editorDraft($workflow);
    ClientCase::factory()->create();
    $staff = staffMember($role);

    $this->actingAs($staff, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft'])->assertNotFound();
    $this->actingAs($staff, 'staff')->delete("/workflows/{$workflow->public_id}/entwurf")->assertNotFound();
    $this->actingAs($staff, 'staff')->postJson("/workflows/{$workflow->public_id}/testlauf", ['graph' => editorGraph('x')])->assertNotFound();

    expect($draft->refresh()->status)->toBe(WorkflowVersionStatus::Draft);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('refuses a draft and a publish with an empty wait amount', function (?int $amount, bool $refused) {
    $workflow = publishedWorkflow();
    $graph = ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'warten'],
        ['id' => 'warten', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => $amount, 'unit' => 'days'], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];

    $response = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => $graph, 'expected_revision' => $workflow->published->revision()]);

    $refused
        ? $response->assertSessionHasErrors(['graph.nodes.1.params.amount' => 'Bitte eine Anzahl eingeben.'])
        : $response->assertSessionHasNoErrors();
    $saved = $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->first()?->graph;

    expect($saved === null ? null : [$saved['schema_version'], array_column($saved['nodes'], 'type', 'id')])
        ->toBe($refused ? null : [1, ['start' => 'trigger', 'warten' => 'wait', 'end' => 'end']])
        ->and(collect(app(WorkflowGraphCheck::class)->errors($graph))->pluck('message')->contains('Bitte eine Anzahl eingeben.'))->toBe($refused);
})->with([
    'empty' => [null, true],
    'two days' => [2, false],
]);
