<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Shoot;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\AdoptQuoteRecipient;
use App\Quotes\Actions\CreateQuote;
use App\Quotes\Actions\DeleteQuote;
use App\Quotes\Actions\DuplicateQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

function quoteApi(string $key, Capability ...$extraScopes)
{
    return test()->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes, ...$extraScopes)->create()))
        ->withHeader('Idempotency-Key', $key);
}

function expectCalls(string $action, int $times): void
{
    $dependencies = array_map(
        fn (ReflectionParameter $parameter) => app($parameter->getType()->getName()),
        (new ReflectionClass($action))->getConstructor()?->getParameters() ?? [],
    );

    test()->instance($action, Mockery::mock($action, $dependencies)->makePartial()->shouldReceive('__invoke')->times($times)->passthru()->getMock());
}

it('creates quotes and addenda through CreateQuote from admin and api', function () {
    expectCalls(CreateQuote::class, 4);
    [$user, $project] = studioWithProject();
    $accepted = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Accepted]);

    test()->actingAs($user, 'staff');
    test()->post("/auftraege/{$project->public_id}/angebote")->assertRedirect();
    test()->post("/auftraege/{$project->public_id}/angebote", ['addendum_to' => $accepted->public_id])->assertRedirect();

    useSurface(Surface::API);
    quoteApi('create')->postJson("/api/cases/{$project->public_id}/quotes", [])->assertCreated();
    quoteApi('addendum')->postJson("/api/quotes/{$accepted->public_id}/addendum")->assertCreated();

    expect($project->quotes()->count())->toBe(5);
});

it('duplicates quotes through DuplicateQuote from admin and api', function () {
    expectCalls(DuplicateQuote::class, 2);
    [$user, $project] = studioWithProject();
    $quote = Quote::factory()->for($project, 'case')->create();

    test()->actingAs($user, 'staff')->post("/angebote/{$quote->public_id}/duplizieren")->assertRedirect();

    useSurface(Surface::API);
    quoteApi('duplicate')->postJson("/api/quotes/{$quote->public_id}/duplicate")->assertCreated();

    expect($project->quotes()->count())->toBe(3);
});

it('deletes draft quotes through DeleteQuote from admin and api', function () {
    expectCalls(DeleteQuote::class, 4);
    [$user, $project] = studioWithProject();
    $adminDraft = Quote::factory()->for($project, 'case')->create();
    $apiDraft = Quote::factory()->for($project, 'case')->create();
    $sent = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent]);

    test()->actingAs($user, 'staff');
    test()->delete("/angebote/{$adminDraft->public_id}")->assertRedirect();
    test()->delete("/angebote/{$sent->public_id}")->assertStatus(422);

    useSurface(Surface::API);
    quoteApi('delete')->deleteJson("/api/quotes/{$apiDraft->public_id}")->assertNoContent();
    quoteApi('delete-sent')->deleteJson("/api/quotes/{$sent->public_id}")->assertUnprocessable();

    expect($project->quotes()->pluck('id')->all())->toBe([$sent->id]);
});

it('adopts the recipient address through AdoptQuoteRecipient from admin and api', function () {
    expectCalls(AdoptQuoteRecipient::class, 2);
    [$user, $project] = studioWithProject();
    $contact = Contact::factory()->create();
    $quote = Quote::factory()->for($project, 'case')->create([
        'recipient_contact_id' => $contact->id, 'recipient_street' => 'Weg 1', 'recipient_postcode' => '07743', 'recipient_city' => 'Jena',
    ]);

    test()->actingAs($user, 'staff')->post("/angebote/{$quote->public_id}/empfaenger-uebernehmen")->assertRedirect();

    useSurface(Surface::API);
    quoteApi('adopt', Capability::ManageContacts)->postJson("/api/quotes/{$quote->public_id}/adopt-recipient")->assertOk();

    expect($contact->fresh()->city)->toBe('Jena');
});

it('B-2: requires manage_packages for save-as-package and manage_contacts for adopt-recipient across API and admin', function () {
    [$admin, $project] = studioWithProject();
    $contact = Contact::factory()->create(['city' => 'Altstadt']);
    $quote = Quote::factory()->for($project, 'case')->create([
        'recipient_contact_id' => $contact->id,
        'recipient_street' => 'Weg 1',
        'recipient_postcode' => '07743',
        'recipient_city' => 'Neustadt',
    ]);
    QuoteItem::factory()->for($quote)->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000]);

    // Crewed contributor has ManageQuotes, NOT ManageContacts -> admin adopt-recipient must forbid.
    $contributor = staffMember(StaffRole::Contributor);
    $shoot = Shoot::factory()->for($project, 'case')->create();
    CrewAssignment::create(['shoot_id' => $shoot->id, 'user_id' => $contributor->id]);

    $this->actingAs($contributor, 'staff')
        ->post("/angebote/{$quote->public_id}/empfaenger-uebernehmen")
        ->assertForbidden();

    expect($contact->fresh()->city)->toBe('Altstadt');

    // API token with only ManageQuotes -> 403 on both save-as-package and adopt-recipient.
    useSurface(Surface::API);
    Auth::forgetGuards();
    quoteApi('b2-pkg-denied')
        ->postJson("/api/quotes/{$quote->public_id}/save-as-package", ['name' => 'Ohne Paketrecht'])
        ->assertForbidden();

    Auth::forgetGuards();
    quoteApi('b2-adopt-denied')
        ->postJson("/api/quotes/{$quote->public_id}/adopt-recipient")
        ->assertForbidden();

    expect($contact->fresh()->city)->toBe('Altstadt');

    // With ManagePackages / ManageContacts -> allowed.
    Auth::forgetGuards();
    quoteApi('b2-pkg-ok', Capability::ManagePackages)
        ->postJson("/api/quotes/{$quote->public_id}/save-as-package", ['name' => 'Mit Paketrecht'])
        ->assertCreated();

    Auth::forgetGuards();
    quoteApi('b2-adopt-ok', Capability::ManageContacts)
        ->postJson("/api/quotes/{$quote->public_id}/adopt-recipient")
        ->assertOk();

    expect($contact->fresh()->city)->toBe('Neustadt');
});

it('accepts quotes through AcceptQuote from admin, portal, share link and api', function () {
    expectCalls(AcceptQuote::class, 4);
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
    [$user, $project] = studioWithProject();
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $sent = fn () => Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent, 'sent_at' => now(), 'valid_until' => now()->addDays(14), 'recipient_contact_id' => $contact->id,
    ]);
    [$admin, $share, $api] = [$sent(), $sent(), $sent()];

    test()->actingAs($user, 'staff')->post("/angebote/{$admin->public_id}/angenommen")->assertRedirect();

    useSurface(Surface::PORTAL);
    test()->actingAs($contact, 'portal')->post("/projekte/{$project->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();
    test()->post("/angebot/{$share->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    useSurface(Surface::API);
    quoteApi('accept')->postJson("/api/quotes/{$api->public_id}/accept")->assertOk();
});
