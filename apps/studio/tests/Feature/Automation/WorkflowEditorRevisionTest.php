<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use App\Enums\StaffRole;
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

function editorDraft(WorkflowDefinition $workflow, ?array $graph = null): WorkflowVersion
{
    return $workflow->versions()->create([
        'version' => (int) $workflow->versions()->max('version') + 1,
        'status' => WorkflowVersionStatus::Draft,
        'graph' => $graph ?? editorGraph('Neu'),
    ]);
}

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
