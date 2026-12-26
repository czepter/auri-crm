<?php

use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function staff(StaffRole $role): User
{
    return User::factory()->withMfa()->create(['role' => $role]);
}

function crewedProject(User $user): ClientCase
{
    $project = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($project, 'case')->create();
    CrewAssignment::factory()->for($shoot)->for($user)->create();

    return $project;
}

it('lets only the owner book a project, and refuses lost projects', function () {
    $project = ClientCase::factory()->create();
    Shoot::factory()->for($project, 'case')->create();

    $this->actingAs(staff(StaffRole::Manager), 'staff')
        ->post("/auftraege/{$project->public_id}/buchung")
        ->assertForbidden();

    expect($project->fresh()->isBooked())->toBeFalse();

    $this->actingAs(staff(StaffRole::Admin), 'staff')
        ->post("/auftraege/{$project->public_id}/buchung")
        ->assertRedirect();

    expect($project->fresh()->isBooked())->toBeTrue();

    $lost = ClientCase::factory()->create();
    Shoot::factory()->for($lost, 'case')->create();
    Lead::factory()->for($lost, 'case')->lost()->create();

    $this->actingAs(staff(StaffRole::Admin), 'staff')
        ->post("/auftraege/{$lost->public_id}/buchung")
        ->assertForbidden();
});

it('keeps the address book to the roles that hold the relationship', function (StaffRole $role, int $status) {
    $this->actingAs(staff($role), 'staff')->get('/kontakte')->assertStatus($status);
})->with([
    [StaffRole::Admin, 200],
    [StaffRole::Manager, 200],
    [StaffRole::Contributor, 403],
    [StaffRole::Reader, 403],
]);

it('scopes a second shooter to only their assigned projects and tasks', function () {
    $nina = staff(StaffRole::Contributor);
    $mine = crewedProject($nina);
    markBooked($mine);
    $myTask = Task::factory()->for($mine, 'case')->create();

    $theirs = ClientCase::factory()->create(['name' => 'Fremdes Projekt']);
    markBooked($theirs);
    Shoot::factory()->for($theirs, 'case')->create();
    $theirTask = Task::factory()->create();

    $this->actingAs($nina, 'staff');
    $this->get("/auftraege/{$mine->public_id}")->assertOk();
    $this->get("/auftraege/{$theirs->public_id}")->assertForbidden();

    expect(collect(props('/projekte')['projects'])->pluck('name')->all())
        ->not->toContain('Fremdes Projekt');

    $this->post("/aufgaben/{$myTask->public_id}/erledigt")->assertRedirect();
    expect($myTask->fresh()->isDone())->toBeTrue();

    $this->post("/aufgaben/{$theirTask->public_id}/erledigt")->assertForbidden();
    expect($theirTask->fresh()->isDone())->toBeFalse();
});

it('lets a contributor move a crewed shoot, but never reassign crew or book', function () {
    $nina = staff(StaffRole::Contributor);
    $project = crewedProject($nina);
    $shoot = $project->shoots()->sole()->fresh();
    $shoot->update(['status' => ShootStatus::Culling]);

    $this->actingAs($nina, 'staff')
        ->post("/shootings/{$shoot->public_id}/status", ['status' => 'editing'])
        ->assertRedirect();

    $this->post("/shootings/{$shoot->public_id}/crew", [
        'user' => $nina->public_id,
        'role' => 'contributor',
    ])->assertForbidden();

    $this->post("/auftraege/{$project->public_id}/buchung")->assertForbidden();
});

it('opens document templates to ManageShoots roles and refuses crew roles', function (StaffRole $role, int $status) {
    $this->actingAs(staff($role), 'staff')->get('/vorlagen?typ=dokumente')->assertStatus($status);
})->with([
    [StaffRole::Admin, 200],
    [StaffRole::Manager, 200],
    [StaffRole::Contributor, 404],
    [StaffRole::Reader, 404],
]);

it('gives every role a capability set that is a subset of the owner', function () {
    $owner = array_map(fn (Capability $c) => $c->value, StaffRole::Admin->capabilities());

    foreach (StaffRole::cases() as $role) {
        $held = array_map(fn (Capability $c) => $c->value, $role->capabilities());

        expect(array_diff($held, $owner))->toBe([]);
    }
});
