<?php

use App\Crm\Enums\ProjectFieldType;
use App\Crm\Models\ProjectField;
use App\Crm\Models\ProjectType;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('scopes project field updates and deletes to their owning project type', function () {
    $admin = staffMember(StaffRole::Admin);
    $wedding = ProjectType::factory()->create(['key' => 'wedding_custom', 'name' => 'Hochzeit Spezial']);
    $portrait = ProjectType::factory()->create(['key' => 'portrait_custom', 'name' => 'Portrait Spezial']);
    $portraitField = ProjectField::factory()->for($portrait, 'projectType')->create([
        'label' => 'Hintergrund',
        'type' => ProjectFieldType::Text,
    ]);

    $this->actingAs($admin, 'staff')
        ->patch("/projekttypen/{$wedding->public_id}/felder/{$portraitField->public_id}", [
            'label' => 'Überschrieben',
            'type' => ProjectFieldType::Text->value,
        ])
        ->assertNotFound();

    $this->actingAs($admin, 'staff')
        ->delete("/projekttypen/{$wedding->public_id}/felder/{$portraitField->public_id}")
        ->assertNotFound();

    expect($portraitField->fresh()->label)->toBe('Hintergrund');

    $this->actingAs($admin, 'staff')
        ->patch("/projekttypen/{$portrait->public_id}/felder/{$portraitField->public_id}", [
            'label' => 'Kulisse',
            'type' => ProjectFieldType::Text->value,
        ])
        ->assertRedirect();

    expect($portraitField->fresh()->label)->toBe('Kulisse');

    $this->actingAs($admin, 'staff')
        ->delete("/projekttypen/{$portrait->public_id}/felder/{$portraitField->public_id}")
        ->assertRedirect();

    expect(ProjectField::find($portraitField->id))->toBeNull();
});
