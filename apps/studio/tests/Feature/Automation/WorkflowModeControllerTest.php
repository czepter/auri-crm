<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lets the owner set a mode and the pause switch and audits both', function () {
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->patch("/workflows/{$workflow->public_id}", ['mode' => 'automatic'])->assertRedirect();
    $this->actingAs($owner, 'staff')->patch('/workflows/pause', ['paused' => true])
        ->assertRedirect()->assertSessionHas('status', 'Alle Workflows pausiert.');

    expect($workflow->refresh()->mode)->toBe(WorkflowMode::Automatic)
        ->and(StudioSettings::current()->workflows_paused)->toBeTrue()
        ->and(AuditLog::where('event', 'workflow.mode_changed')->where('subject', $workflow->public_id)->count())->toBe(1)
        ->and(AuditLog::where('event', 'studio_settings.updated')->count())->toBe(1);
});

it('hides both controls from everyone but the owner', function (StaffRole $role) {
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $staff = staffMember($role);

    $this->actingAs($staff, 'staff')->patch("/workflows/{$workflow->public_id}", ['mode' => 'automatic'])->assertNotFound();
    $this->actingAs($staff, 'staff')->patch('/workflows/pause', ['paused' => true])->assertNotFound();

    expect($workflow->refresh()->mode)->toBe(WorkflowMode::Off)
        ->and(StudioSettings::current()->workflows_paused)->toBeFalse();
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('has no paused mode', function () {
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/workflows/{$workflow->public_id}", ['mode' => 'paused'])
        ->assertSessionHasErrors('mode');
});
