<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function listedWorkflow(string $name): WorkflowDefinition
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

function listedRun(WorkflowDefinition $workflow, WorkflowRunStatus $status, CarbonImmutable $at, string $key): WorkflowRun
{
    $run = WorkflowRun::create([
        'workflow_definition_id' => $workflow->id,
        'workflow_version_id' => $workflow->published->id,
        'case_id' => ClientCase::factory()->create()->id,
        'status' => $status,
        'current_node_id' => 'start',
        'dedupe_key' => $key,
    ]);
    $run->forceFill(['updated_at' => $at])->saveQuietly();

    return $run;
}

it('lists the latest run of each workflow with the case of a failed one', function () {
    $quiet = listedWorkflow('Ruhig');
    $broken = listedWorkflow('Kaputt');
    $fixed = listedWorkflow('Repariert');
    $now = CarbonImmutable::now();
    listedRun($broken, WorkflowRunStatus::Done, $now->subDays(3), 'a');
    $failed = listedRun($broken, WorkflowRunStatus::Failed, $now->subHour(), 'b');
    listedRun($fixed, WorkflowRunStatus::Failed, $now->subDays(2), 'c');
    listedRun($fixed, WorkflowRunStatus::Done, $now->subHour(), 'd');
    listedRun(listedWorkflow('Wartend'), WorkflowRunStatus::Waiting, $now, 'e');
    $broken->versions()->create(['version' => 2, 'status' => WorkflowVersionStatus::Draft, 'graph' => $broken->published->graph]);

    $workflows = collect($this->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/workflows')->inertiaProps('workflows'))->keyBy('name');

    expect($workflows['Ruhig']['lastRun'])->toBeNull()
        ->and($workflows['Kaputt']['lastRun']['failed'])->toBeTrue()
        ->and($workflows['Kaputt']['lastRun']['case'])->toBe($failed->case->public_id)
        ->and($workflows['Repariert']['lastRun']['failed'])->toBeFalse()
        ->and($workflows['Repariert']['lastRun']['status'])->toBe('done')
        ->and($workflows['Wartend']['lastRun']['status'])->toBe('waiting')
        ->and($workflows['Ruhig']['draftVersion'])->toBeNull()
        ->and($workflows['Ruhig']['nextVersion'])->toBe(2)
        ->and($workflows['Kaputt']['draftVersion'])->toBe(2)
        ->and($workflows['Kaputt']['nextVersion'])->toBe(2)
        ->and(CarbonImmutable::parse($workflows['Repariert']['lastRun']['at'])->diffInMinutes($now->subHour(), true))->toBeLessThan(1);
});

it('lets the owner delete a workflow and audits it', function () {
    $workflow = listedWorkflow('Weg');
    listedRun($workflow, WorkflowRunStatus::Done, CarbonImmutable::now(), 'a');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->delete("/workflows/{$workflow->public_id}")->assertRedirect('/workflows');

    expect(WorkflowDefinition::count())->toBe(0)
        ->and(WorkflowRun::count())->toBe(0)
        ->and(AuditLog::where('event', 'workflow.deleted')->where('subject', $workflow->public_id)->count())->toBe(1);
});

it('hides deleting and applying the standard from everyone but the owner', function (StaffRole $role) {
    $workflow = listedWorkflow('Bleibt');
    $staff = staffMember($role);

    $this->actingAs($staff, 'staff')->delete("/workflows/{$workflow->public_id}")->assertNotFound();
    $this->actingAs($staff, 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen")->assertNotFound();

    expect(WorkflowDefinition::count())->toBe(1);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('writes the newer standard and publishes it in one request', function () {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'zahlungen')->sole();
    $workflow->update(['source_template_version' => 0]);
    $templates = app(WorkflowTemplates::class);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])
        ->assertRedirect();

    expect($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->count())->toBe(0)
        ->and($workflow->refresh()->published->version)->toBe(2)
        ->and($workflow->published->graph)->toEqual($templates->graph($templates->find('zahlungen')))
        ->and($workflow->source_template_version)->toBe($templates->find('zahlungen')['version'])
        ->and(AuditLog::where('event', 'workflow.published')->where('subject', $workflow->public_id)->count())->toBe(1);
});
