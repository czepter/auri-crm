<?php

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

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
