<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
});

function roleCase(): array
{
    $case = ClientCase::factory()->wedding()->create();
    $primary = Contact::factory()->create(['name' => 'Jana Rahn']);
    $case->attachContact($primary, CaseContactRole::Primary);
    Lead::factory()->for($case, 'case')->create();

    return [$case, $primary];
}

function secondPerson(ClientCase $case, string $role = 'Planung'): Contact
{
    $contact = Contact::factory()->create(['name' => 'Tom Rahn']);
    $case->attachContact($contact, $role);

    return $contact;
}

function storedRole(Contact $contact): ?string
{
    return DB::table('case_contacts')->where('contact_id', $contact->id)->value('role');
}

function eraseContact(Contact $contact): void
{
    Storage::fake('media');
    Storage::fake('documents');

    test()->post("/kontakte/{$contact->public_id}/dsgvo/loeschen")->assertSessionHasNoErrors();
}

it('normalises typed roles on admin and api while preserving free roles', function (string $typed, string $stored) {
    [$case] = roleCase();
    $adminContact = Contact::factory()->create();

    $this->post("/anfragen/{$case->public_id}/kontakte", ['contact_id' => $adminContact->public_id, 'role' => $typed])
        ->assertSessionHasNoErrors();
    expect(storedRole($adminContact))->toBe($stored);

    useSurface(Surface::API);
    $apiContact = Contact::factory()->create();
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots, Capability::ManageContacts)->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', "role-{$stored}")
        ->postJson("/api/cases/{$case->public_id}/contacts", ['contact_id' => $apiContact->public_id, 'role' => $typed])
        ->assertCreated()
        ->assertJson(['role' => $stored]);

    expect(storedRole($apiContact))->toBe($stored);
})->with([
    ['Partner/in', 'partner'],
    ['zahlt', 'payer'],
    [' Trauzeugin ', 'Trauzeugin'],
]);

it('refuses a second primary contact across patch, add and api without partial writes', function (string $typed) {
    [$case, $primary] = roleCase();
    markBooked($case);
    $existing = secondPerson($case);

    $this->patch("/auftraege/{$case->public_id}", [
        'name' => 'Neuer Titel',
        'people' => [
            ['id' => $primary->public_id, 'name' => 'Jana Kleist', 'email' => $primary->email, 'role' => 'primary'],
            ['id' => $existing->public_id, 'name' => 'Tom Kleist', 'email' => $existing->email, 'role' => $typed],
        ],
    ])->assertSessionHasErrors('people.1.role');

    expect($primary->fresh()->name)->toBe('Jana Rahn')
        ->and($case->fresh()->name)->toBe($case->name);

    $stranger = Contact::factory()->create();
    $this->post("/anfragen/{$case->public_id}/kontakte", ['contact_id' => $stranger->public_id, 'role' => $typed])
        ->assertSessionHasErrors('role');

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots, Capability::ManageContacts)->create();
    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', "primary-{$typed}")
        ->postJson("/api/cases/{$case->public_id}/contacts", ['contact_id' => $stranger->public_id, 'role' => $typed])
        ->assertUnprocessable();
})->with(['Hauptkontakt', ' PRIMARY ']);

it('hands the primary role to a partner on erasure, never to a free role or unnormalised non-primary', function () {
    [$partnerCase, $primary1] = roleCase();
    $partner = secondPerson($partnerCase, 'Partner');
    eraseContact($primary1);
    expect(storedRole($partner))->toBe('primary');

    [$freeCase, $primary2] = roleCase();
    $guest = secondPerson($freeCase, 'Trauzeugin');
    eraseContact($primary2);
    expect(storedRole($guest))->toBe('Trauzeugin')
        ->and($freeCase->primaryContact())->toBeNull();

    [$legacyCase, $primary3] = roleCase();
    $nonPrimary = secondPerson($legacyCase);
    DB::table('case_contacts')->where('contact_id', $nonPrimary->id)->update(['role' => 'hauptkontakt']);
    expect($legacyCase->primaryContact()->id)->toBe($primary3->id);
});
