<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::factory()->withMfa()->create();
    $this->actingAs($this->staff, 'staff');
});

function leadWithPrimary(): Lead
{
    $project = ClientCase::factory()->wedding()->create(['name' => 'Rahn']);
    Shoot::factory()->for($project, 'case')->primary()->on('2027-06-12')->create();
    $project->attachContact(Contact::factory()->create(['name' => 'Jana Rahn']), CaseContactRole::Primary);

    return Lead::factory()->for($project, 'case')->create(['inquiry_text' => 'Wir heiraten auf Gut Basthorst.']);
}

it('keeps a freely written role as it was typed', function () {
    $lead = leadWithPrimary();

    $this->post("/anfragen/{$lead->case->public_id}/kontakte", [
        'name' => 'Kerstin Voß',
        'email' => 'kv@feierwerk.de',
        'role' => 'Trauredner',
    ])->assertRedirect();

    $roles = $lead->case->contacts()->pluck('case_contacts.role');

    expect($roles)->toContain('Trauredner');
});

it('refuses to add a second primary contact', function () {
    $lead = leadWithPrimary();

    $this->post("/anfragen/{$lead->case->public_id}/kontakte", [
        'name' => 'Michael Rahn',
        'role' => CaseContactRole::Primary->value,
    ])->assertSessionHasErrors('role');

    expect($lead->case->contacts()->count())->toBe(1);
});

it('refuses to remove the primary contact', function () {
    $lead = leadWithPrimary();
    $primary = $lead->case->contacts()->first();

    $this->delete("/anfragen/{$lead->case->public_id}/kontakte/{$primary->public_id}")->assertStatus(422);

    expect($lead->case->contacts()->count())->toBe(1);
});

it('removes anybody else', function () {
    $lead = leadWithPrimary();
    $planner = Contact::factory()->create(['name' => 'Kerstin Voß']);
    $lead->case->attachContact($planner, 'Planung');

    $this->delete("/anfragen/{$lead->case->public_id}/kontakte/{$planner->public_id}")->assertRedirect();

    expect($lead->case->contacts()->count())->toBe(1);
});

// Eine bekannte Adresse ist dieselbe Person — dieselbe Regel, nach der die
// Erfassung ihren Kontakt auflöst.
it('links the contact behind a known address instead of writing a second one', function () {
    $lead = leadWithPrimary();
    $known = Contact::factory()->create(['name' => 'Katrin Brandes', 'email' => 'katrin@brandes-floral.de']);

    $this->post("/anfragen/{$lead->case->public_id}/kontakte", [
        'name' => 'K. Brandes',
        'email' => 'katrin@brandes-floral.de',
        'role' => 'Floristik',
    ])->assertRedirect();

    expect($lead->case->contacts()->pluck('contacts.id'))->toContain($known->id)
        ->and(Contact::where('email', 'katrin@brandes-floral.de')->count())->toBe(1);
});

// Jede Karte schickt ihre eigene Teilmenge, seit es keinen Bearbeiten-Modus
// über den ganzen Bildschirm mehr gibt.
it('leaves the inquiry text alone when only the people were sent', function () {
    $lead = leadWithPrimary();
    $primary = $lead->case->contacts()->first();

    $this->patch("/anfragen/{$lead->case->public_id}", [
        'people' => [
            ['id' => $primary->public_id, 'name' => 'Jana Rahn-Kleist', 'role' => 'Hauptkontakt'],
        ],
    ])->assertRedirect();

    expect($lead->fresh()->inquiry_text)->toBe('Wir heiraten auf Gut Basthorst.')
        ->and($primary->fresh()->name)->toBe('Jana Rahn-Kleist');
});

// Eine Verschiebung ist der häufigste Vorgang überhaupt und war bis hierher
// ein 422, sobald gebucht war.
it('moves a date after the booking', function () {
    $lead = leadWithPrimary();
    markBooked($lead->case);
    $shoot = $lead->case->shoots()->first();

    $this->patch("/anfragen/{$lead->case->public_id}", [
        'shoots' => [
            ['id' => $shoot->public_id, 'date' => '2027-06-19', 'venue_name' => 'Gut Basthorst'],
        ],
    ])->assertRedirect();

    expect($shoot->fresh()->date->toDateString())->toBe('2027-06-19');
});

it('refuses a contributor attaching a foreign contact', function () {
    $lead = leadWithPrimary();
    $contributor = staffMember(StaffRole::Contributor);
    CrewAssignment::factory()->for($lead->case->shoots()->first())->for($contributor)->create();
    $victim = Contact::factory()->create();

    $this->actingAs($contributor, 'staff')
        ->post("/anfragen/{$lead->case->public_id}/kontakte", ['contact_id' => $victim->public_id])
        ->assertForbidden();

    $this->actingAs($contributor, 'staff')
        ->post("/anfragen/{$lead->case->public_id}/kontakte", ['name' => 'Neu', 'email' => 'neu@example.test'])
        ->assertRedirect();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/anfragen/{$lead->case->public_id}/kontakte", ['contact_id' => $victim->public_id])
        ->assertRedirect();
});

// AURIC-345: „Speichern“ nimmt die neue Zeile mit, ganz oder gar nicht.
it('attaches the new row together with the edited people', function () {
    $lead = leadWithPrimary();
    $primary = $lead->case->contacts()->first();
    $known = Contact::factory()->create(['name' => 'Tom Rahn']);

    $this->patch("/anfragen/{$lead->case->public_id}", [
        'people' => [['id' => $primary->public_id, 'name' => 'Jana Rahn-Kleist', 'role' => 'primary']],
        'contact' => ['contact_id' => $known->public_id, 'role' => 'Partner'],
    ])->assertSessionHasNoErrors();

    $this->patch("/anfragen/{$lead->case->public_id}", [
        'contact' => ['name' => 'Mara Ost', 'email' => 'mara@example.test'],
    ])->assertSessionHasNoErrors();

    expect($lead->case->contacts()->pluck('case_contacts.role', 'contacts.name')->sortKeys()->all())->toBe([
        'Jana Rahn-Kleist' => 'primary',
        'Mara Ost' => CaseContactRole::Partner->label(),
        'Tom Rahn' => 'Partner',
    ]);
});

it('saves nothing when the new row fails', function (array $row, string $field) {
    $lead = leadWithPrimary();
    $primary = $lead->case->contacts()->first();
    $row = array_map(fn ($value) => $value === 'PRIMARY' ? $primary->public_id : $value, $row);

    $this->patch("/anfragen/{$lead->case->public_id}", [
        'people' => [['id' => $primary->public_id, 'name' => 'Jana Rahn-Kleist', 'role' => 'primary']],
        'contact' => $row,
    ])->assertSessionHasErrors("contact.{$field}");

    expect($primary->fresh()->name)->toBe('Jana Rahn')
        ->and($lead->case->contacts()->count())->toBe(1)
        ->and(Contact::count())->toBe(1);
})->with([
    'ungültige E-Mail' => [['name' => 'Mara Ost', 'email' => 'mara@'], 'email'],
    'schon eingetragen' => [['contact_id' => 'PRIMARY', 'role' => 'Partner'], 'contact_id'],
    'Hauptkontakt als Rolle' => [['name' => 'Mara Ost', 'role' => 'Hauptkontakt'], 'role'],
]);

it('refuses a second row for a contact already on the case', function () {
    $lead = leadWithPrimary();
    $tom = Contact::factory()->create(['name' => 'Tom Rahn']);
    $lead->case->attachContact($tom, 'Partner');

    $this->post("/anfragen/{$lead->case->public_id}/kontakte", ['contact_id' => $tom->public_id, 'role' => 'Partner'])
        ->assertSessionHasErrors('contact_id');
    $this->post("/anfragen/{$lead->case->public_id}/kontakte", ['contact_id' => $tom->public_id, 'role' => 'Zahlt'])
        ->assertSessionHasErrors('contact_id');

    expect($lead->case->contacts()->count())->toBe(2);
});

it('refuses a contributor saving a foreign contact with the card', function () {
    $lead = leadWithPrimary();
    $contributor = staffMember(StaffRole::Contributor);
    CrewAssignment::factory()->for($lead->case->shoots()->first())->for($contributor)->create();
    $victim = Contact::factory()->create();

    $this->actingAs($contributor, 'staff')
        ->patch("/anfragen/{$lead->case->public_id}", ['contact' => ['contact_id' => $victim->public_id]])
        ->assertForbidden();

    expect($lead->case->contacts()->count())->toBe(1);
});
