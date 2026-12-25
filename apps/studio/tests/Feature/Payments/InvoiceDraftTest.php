<?php

use App\Crm\Models\ClientCase;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

it('keeps a half-filled form as a draft without drawing a number, and drops it once issued', function () {
    Storage::fake('documents');
    Bus::fake();

    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $admin->post('/rechnungen/entwuerfe', ['contact' => ['name' => 'Jonas Gast'], 'items' => [['title' => '']]])
        ->assertRedirect('/rechnungen/entwuerfe/'.InvoiceDraft::sole()->public_id);

    expect(Invoice::count())->toBe(0)
        ->and(NumberCounter::query()->where('document_type', DocumentType::Invoice->value)->exists())->toBeFalse();

    $draft = InvoiceDraft::sole();
    $admin->put("/rechnungen/entwuerfe/{$draft->public_id}", ['contact' => ['name' => 'Jonas Gast'], 'items' => [['title' => 'Abzüge', 'unit_price' => 2_000]]])->assertRedirect();
    expect($draft->fresh()->payload['items'][0]['title'])->toBe('Abzüge');

    $row = $admin->get('/rechnungen')->viewData('page')['props']['drafts'][0];
    expect($row['id'])->toBe($draft->public_id)->and($row['amount'])->toBe(2_380)->and($row['recipient'])->toBe('Jonas Gast');

    $props = $admin->get("/rechnungen/entwuerfe/{$draft->public_id}")->assertOk()->viewData('page')['props'];
    expect($props['draft']['id'])->toBe($draft->public_id);

    $admin->post('/rechnungen', [
        'draft_id' => $draft->public_id,
        'contact' => ['name' => 'Jonas Gast'],
        'due_on' => '2026-12-01',
        'items' => [['title' => 'Abzüge', 'quantity' => 1, 'unit_price' => 2_000]],
    ])->assertRedirect();

    expect(Invoice::count())->toBe(1)->and(InvoiceDraft::count())->toBe(0);
});

it('keeps a staff member out of a draft whose project they cannot see', function () {
    $project = ClientCase::factory()->create();
    $draft = InvoiceDraft::create(['case_id' => $project->id, 'payload' => []]);
    $crew = staffMember(StaffRole::Contributor);
    $crew->givePermissionTo(Capability::ManageContracts->value);
    $staff = $this->actingAs($crew, 'staff');

    $staff->get("/rechnungen/entwuerfe/{$draft->public_id}")->assertForbidden();
    $staff->put("/rechnungen/entwuerfe/{$draft->public_id}", [])->assertForbidden();
    $staff->delete("/rechnungen/entwuerfe/{$draft->public_id}")->assertForbidden();

    expect(InvoiceDraft::count())->toBe(1);
});

it('keeps a staff member from issuing with a draft of a project they cannot see', function () {
    $project = ClientCase::factory()->create();
    $draft = InvoiceDraft::create(['case_id' => $project->id, 'payload' => []]);
    $crew = staffMember(StaffRole::Contributor);
    $crew->givePermissionTo(Capability::ManageContracts->value);

    $this->actingAs($crew, 'staff')->post('/rechnungen', [
        'draft_id' => $draft->public_id,
        'contact' => ['name' => 'Jonas Gast'],
        'due_on' => '2026-12-01',
        'items' => [['title' => 'Abzüge', 'quantity' => 1, 'unit_price' => 2_000]],
    ])->assertForbidden();

    expect(InvoiceDraft::count())->toBe(1)->and(Invoice::count())->toBe(0);
});

it('sends a reload of an issued draft on to the invoice instead of a 404', function () {
    Storage::fake('documents');
    Bus::fake();

    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $draft = InvoiceDraft::create(['payload' => []]);

    $admin->post('/rechnungen', [
        'draft_id' => $draft->public_id,
        'contact' => ['name' => 'Jonas Gast'],
        'due_on' => '2026-12-01',
        'items' => [['title' => 'Abzüge', 'quantity' => 1, 'unit_price' => 2_000]],
    ])->assertRedirect();

    $admin->get("/rechnungen/entwuerfe/{$draft->public_id}")
        ->assertRedirect('/rechnungen/'.Invoice::sole()->public_id.'/versenden');

    $admin->get('/rechnungen/entwuerfe/unbekannt')->assertNotFound();
});
