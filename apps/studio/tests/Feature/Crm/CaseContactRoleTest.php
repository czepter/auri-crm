<?php

use App\Crm\Data\CasePersonData;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
});

/** @return array{ClientCase, Contact} */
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

dataset('typed roles', [
    [' partner ', 'partner'],
    ['Partner', 'partner'],
    ['Partner/in', 'partner'],
    ['zahlt', 'payer'],
    [' Trauzeugin ', 'Trauzeugin'],
]);

it('normalises the role added through + Kontakt', function (string $typed, string $stored) {
    [$case] = roleCase();
    $contact = Contact::factory()->create();

    $this->post("/anfragen/{$case->public_id}/kontakte", ['contact_id' => $contact->public_id, 'role' => $typed])
        ->assertSessionHasNoErrors();

    expect(storedRole($contact))->toBe($stored)
        ->and($case->contacts()->whereKey($contact->id)->first()->pivot->role)->toBe($stored);
})->with('typed roles');

it('normalises the role saved with the contact card', function (string $url, string $typed, string $stored) {
    [$case] = roleCase();
    markBooked($case);
    $contact = secondPerson($case);

    $this->patch("/{$url}/{$case->public_id}", [
        'people' => [['id' => $contact->public_id, 'name' => $contact->name, 'email' => $contact->email, 'role' => $typed]],
    ])->assertSessionHasNoErrors();

    expect(storedRole($contact))->toBe($stored);
})->with(['anfragen', 'auftraege'])->with('typed roles');

it('normalises the role sent to the api', function (string $typed, string $stored) {
    useSurface(Surface::API);
    [$case] = roleCase();
    $contact = Contact::factory()->create();
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots, Capability::ManageContacts)->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'role')
        ->postJson("/api/cases/{$case->public_id}/contacts", ['contact_id' => $contact->public_id, 'role' => $typed])
        ->assertCreated()
        ->assertJson(['role' => $stored]);

    expect(storedRole($contact))->toBe($stored);
})->with('typed roles');

it('normalises the role sent through the mcp tool', function () {
    useSurface(Surface::API);
    [$case] = roleCase();
    $contact = Contact::factory()->create();
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots, Capability::ManageContacts)->create();
    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'add_case_contact'));

    CrmServer::tool($tool, ['case' => $case->public_id, 'contact_id' => $contact->public_id, 'role' => 'Partner'])->assertOk();

    expect(storedRole($contact))->toBe('partner');
});

it('saves nothing when a second person is made Hauptkontakt', function (string $url, string $typed) {
    [$case, $primary] = roleCase();
    markBooked($case);
    $contact = secondPerson($case);

    $this->patch("/{$url}/{$case->public_id}", [
        'name' => 'Neuer Titel',
        'inquiry_text' => 'Neuer Text',
        'people' => [
            ['id' => $primary->public_id, 'name' => 'Jana Kleist', 'email' => $primary->email, 'role' => 'primary'],
            ['id' => $contact->public_id, 'name' => 'Tom Kleist', 'email' => $contact->email, 'role' => $typed],
        ],
    ])->assertSessionHasErrors('people.1.role');

    expect(storedRole($contact))->toBe('planner')
        ->and($primary->fresh()->name)->toBe('Jana Rahn')
        ->and($contact->fresh()->name)->toBe('Tom Rahn')
        ->and($case->fresh()->name)->toBe($case->name)
        ->and($case->lead()->value('inquiry_text'))->not->toBe('Neuer Text');
})->with(['anfragen', 'auftraege'])->with(['Hauptkontakt', 'primary', ' PRIMARY ']);

it('refuses a typed Hauptkontakt on + Kontakt and on the api', function (string $typed) {
    [$case] = roleCase();
    $contact = Contact::factory()->create();

    $this->post("/anfragen/{$case->public_id}/kontakte", ['contact_id' => $contact->public_id, 'role' => $typed])
        ->assertSessionHasErrors('role');

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageShoots, Capability::ManageContacts)->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'primary')
        ->postJson("/api/cases/{$case->public_id}/contacts", ['contact_id' => $contact->public_id, 'role' => $typed])
        ->assertUnprocessable();

    expect($case->contacts()->count())->toBe(1);
})->with(['Hauptkontakt', 'primary', ' PRIMARY ']);

it('hands the primary role to a partner typed as a word when the primary is erased', function () {
    [$case, $primary] = roleCase();
    $contact = secondPerson($case, 'Partner');

    eraseContact($primary);

    expect(storedRole($contact))->toBe('primary');
});

it('does not hand the primary role to a free role', function () {
    [$case, $primary] = roleCase();
    $contact = secondPerson($case, 'Trauzeugin');

    eraseContact($primary);

    expect(storedRole($contact))->toBe('Trauzeugin');
});

it('reads a role stored before normalisation as the known one', function () {
    [$case, $primary] = roleCase();
    $contact = secondPerson($case);
    DB::table('case_contacts')->where('contact_id', $contact->id)->update(['role' => 'Partner']);
    $linked = $case->contacts()->whereKey($contact->id)->first();

    expect($linked->pivot->role)->toBe('partner')
        ->and(CasePersonData::fromContact($linked)->role)->toBe('partner');

    eraseContact($primary);

    expect(storedRole($contact))->toBe('primary');
});

it('never reads a stored non-primary row as primary', function () {
    [$case, $primary] = roleCase();
    $contact = secondPerson($case);
    DB::table('case_contacts')->where('contact_id', $contact->id)->update(['role' => 'hauptkontakt']);

    expect($case->contacts()->whereKey($contact->id)->first()->pivot->role)->toBe('hauptkontakt')
        ->and($case->primaryContact()->id)->toBe($primary->id);
});

it('hands the primary role to a person added through + Kontakt with the preset role', function (array $role) {
    [$case, $primary] = roleCase();
    $contact = Contact::factory()->create();

    $this->post("/anfragen/{$case->public_id}/kontakte", ['contact_id' => $contact->public_id, ...$role])
        ->assertSessionHasNoErrors();

    eraseContact($primary);

    expect(storedRole($contact))->toBe('primary');
})->with([
    'ohne Rolle' => [[]],
    'vorbelegt' => [['role' => 'Partner/in']],
]);

it('hands the primary role to a row stored as text before normalisation', function (string $legacy) {
    [$case, $primary] = roleCase();
    $contact = secondPerson($case);
    DB::table('case_contacts')->where('contact_id', $contact->id)->update(['role' => $legacy]);

    eraseContact($primary);

    expect(storedRole($contact))->toBe('primary');
})->with(['Partner', 'Partner/in']);

it('leaves a free role stored before normalisation as it is', function () {
    [$case, $primary] = roleCase();
    $contact = secondPerson($case);
    DB::table('case_contacts')->where('contact_id', $contact->id)->update(['role' => 'Trauzeugin']);

    expect($case->contacts()->whereKey($contact->id)->first()->pivot->role)->toBe('Trauzeugin');

    eraseContact($primary);

    expect(storedRole($contact))->toBe('Trauzeugin')
        ->and($case->primaryContact())->toBeNull();
});
