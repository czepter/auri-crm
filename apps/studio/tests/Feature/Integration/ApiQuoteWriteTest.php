<?php

use App\Catalog\Models\Package;
use App\Crm\Actions\ReadCaseHistory;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes)->create()));
});

it('creates a draft quote and edits one field without losing the rest', function () {
    $project = ClientCase::factory()->create();

    $id = $this->withHeader('Idempotency-Key', 'quote-1')
        ->postJson("/api/cases/{$project->public_id}/quotes", [
            'intro' => 'Hallo ihr zwei',
            'items' => [['title' => 'Reportage 2', 'quantity' => 1, 'unit_price' => 179_000]],
            'stages' => [['percent' => 30, 'label' => 'Anzahlung']],
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', QuoteStatus::Draft->value)
        ->assertJsonPath('data.total', 179_000)
        ->json('data.id');

    $this->withHeader('Idempotency-Key', 'quote-2')
        ->patchJson("/api/quotes/{$id}", ['intro' => 'Liebe Viktoria'])
        ->assertOk()
        ->assertJsonPath('data.intro', 'Liebe Viktoria')
        ->assertJsonPath('data.items.0.title', 'Reportage 2')
        ->assertJsonPath('data.paymentStages.0.label', 'Anzahlung');
});

// #396: the API store created a quote with no number and no recipient,
// unlike the admin store's (Quotes\Http\Controllers\QuoteController::store).
it('gives a new quote a number and the project\'s payer as recipient, like the admin store does', function () {
    $project = ClientCase::factory()->create();
    $payer = Contact::factory()->create();
    $project->attachContact($payer, CaseContactRole::Payer);

    $this->withHeader('Idempotency-Key', 'quote-numbered')
        ->postJson("/api/cases/{$project->public_id}/quotes", [])
        ->assertCreated()
        ->assertJsonPath('data.recipientContact', $payer->public_id)
        ->tap(fn ($response) => expect($response->json('data.number'))->not->toBeNull());
});

it('switches the slider on when a rate arrives without a mode', function () {
    $project = ClientCase::factory()->create();

    $id = $this->withHeader('Idempotency-Key', 'rate-no-mode')
        ->postJson("/api/cases/{$project->public_id}/quotes", ['hourly_rate' => 25_000, 'min_hours' => 4, 'max_hours' => 10, 'hours' => 6])
        ->assertCreated()
        ->assertJsonPath('data.pricingMode', 'choice')
        ->json('data.id');

    $this->withHeader('Idempotency-Key', 'rate-cleared')
        ->patchJson("/api/quotes/{$id}", ['hourly_rate' => null, 'min_hours' => null, 'max_hours' => null, 'hours' => null])
        ->assertOk()
        ->assertJsonPath('data.pricingMode', 'choice');
});

// AURIC-314: update derived the mode from hourly_rate, so a choice quote
// without a rate fell back to classic on any edit that left the mode out.
it('keeps the stored mode on an update without pricing_mode', function (string $mode, ?int $rate, array $change) {
    $quote = Quote::factory()->create(['pricing_mode' => $mode, 'hourly_rate' => $rate, 'min_hours' => $rate ? 2 : null, 'max_hours' => $rate ? 8 : null]);
    QuoteItem::factory()->for($quote)->create(['title' => 'Album', 'selectable' => true, 'selected' => true, 'unit_price' => 30_000]);

    $this->withHeader('Idempotency-Key', "keep-{$mode}-".($rate ?? 'none').'-'.array_key_first($change))
        ->patchJson("/api/quotes/{$quote->public_id}", $change)
        ->assertOk()
        ->assertJsonPath('data.pricingMode', $mode)
        ->assertJsonPath('data.hourlyRate', $rate);

    if (! isset($change['items'])) {
        expect($quote->items()->first())->selectable->toBeTrue()->selected->toBeTrue();
    }
})->with([
    'choice without rate, intro' => ['choice', null, ['intro' => 'Hallo']],
    'choice without rate, items' => ['choice', null, ['items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]]]],
    'choice with rate, intro' => ['choice', 15_000, ['intro' => 'Hallo']],
    'choice with rate, items' => ['choice', 15_000, ['items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]]]],
    'classic, intro' => ['classic', null, ['intro' => 'Hallo']],
    'classic, items' => ['classic', null, ['items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]]]],
]);

it('switches the mode when the update names it', function () {
    $quote = Quote::factory()->create(['pricing_mode' => 'classic']);

    $this->withHeader('Idempotency-Key', 'to-choice')
        ->patchJson("/api/quotes/{$quote->public_id}", ['pricing_mode' => 'choice', 'hourly_rate' => 15_000, 'min_hours' => 2, 'max_hours' => 8])
        ->assertOk()
        ->assertJsonPath('data.pricingMode', 'choice')
        ->assertJsonPath('data.hourlyRate', 15_000);

    $this->withHeader('Idempotency-Key', 'to-classic')
        ->patchJson("/api/quotes/{$quote->public_id}", ['pricing_mode' => 'classic'])
        ->assertOk()
        ->assertJsonPath('data.pricingMode', 'classic')
        ->assertJsonPath('data.hourlyRate', null);
});

it('refuses a rate on a classic quote unless the mode switches with it', function () {
    $quote = Quote::factory()->create(['pricing_mode' => 'classic']);

    $this->withHeader('Idempotency-Key', 'classic-rate')
        ->patchJson("/api/quotes/{$quote->public_id}", ['hourly_rate' => 15_000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('hourly_rate');

    expect($quote->fresh())->pricing_mode->value->toBe('classic')->hourly_rate->toBeNull();
});

it('keeps line VAT rates and stage notes and due dates the update leaves out', function () {
    $quote = Quote::factory()->create();
    QuoteItem::factory()->for($quote)->create(['vat_rate' => 700]);
    $quote->paymentStages()->create(['percent' => 30, 'label' => 'Anzahlung', 'minimum' => 0, 'sort_order' => 0, 'note' => 'bei Buchung', 'due_on' => '2027-03-01']);

    $this->withHeader('Idempotency-Key', 'keep-vat-stage')
        ->patchJson("/api/quotes/{$quote->public_id}", ['intro' => 'Hallo'])
        ->assertOk()
        ->assertJsonPath('data.paymentStages.0.note', 'bei Buchung')
        ->assertJsonPath('data.paymentStages.0.dueOn', '2027-03-01');

    expect($quote->items()->first()->vat_rate)->toBe(700);
});

it('starts a quote from a listed package, keeping its lines under a new intro', function () {
    $package = Package::factory()->create(['name' => 'Reportage 2']);
    $package->items()->create(['title' => 'Reportage 10 Stunden', 'quantity' => 1, 'unit_price' => 179_000]);
    $project = ClientCase::factory()->create();

    $id = $this->getJson('/api/packages')->assertOk()->json('data.0.id');

    $this->withHeader('Idempotency-Key', 'from-package')
        ->postJson("/api/cases/{$project->public_id}/quotes", ['package' => $id, 'intro' => 'Hallo'])
        ->assertCreated()
        ->assertJsonPath('data.items.0.title', 'Reportage 10 Stunden')
        ->assertJsonPath('data.total', 179_000)
        ->assertJsonPath('data.intro', 'Hallo');
});

// The case the tool exists for: a booking that happened by mail, entered
// after the fact, without mailing the client a quote they signed long ago.
it('records a past quote as sent and accepted, silently', function () {
    Notification::fake();
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['valid_until' => '2018-12-31']);

    $this->withHeaders(['Idempotency-Key' => 'send-1', 'X-Silent-Write' => '1'])
        ->postJson("/api/quotes/{$quote->public_id}/send", ['sent_at' => '2018-11-20'])
        ->assertOk();

    $this->withHeaders(['Idempotency-Key' => 'accept-1', 'X-Silent-Write' => '1'])
        ->postJson("/api/quotes/{$quote->public_id}/accept", ['accepted_at' => '2018-12-03'])
        ->assertOk()
        ->assertJsonPath('data.status', QuoteStatus::Accepted->value);

    expect($quote->fresh()->accepted_at->toDateString())->toBe('2018-12-03')
        ->and($quote->fresh()->sent_at->toDateString())->toBe('2018-11-20')
        // #396: a silent send never left the app, so it is channel self —
        // MarkQuoteSent's own value, not SendQuote's 'mail'.
        ->and($quote->fresh()->sent_channel)->toBe('self');
    Notification::assertNothingSent();
});

it('names nobody for a yes recorded through a token without a person', function () {
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent]);

    $this->withHeader('Idempotency-Key', 'accept-nobody')
        ->postJson("/api/quotes/{$quote->public_id}/accept")
        ->assertOk();

    $row = collect(app(ReadCaseHistory::class)($project, staffMember(StaffRole::Admin))->rows)->sole();

    expect($row->label)->toContain('angenommen')->and($row->actor)->toBeNull();
});

// #396: AcceptQuote::configuration() deselects every switchable line the
// caller does not name, and the API passed it none at all.
it('keeps the add-ons the client switched on when accepting an hourly quote', function () {
    $project = ClientCase::factory()->create();
    $project->attachContact($contact = Contact::factory()->create(), CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'pricing_mode' => 'choice',
        'hourly_rate' => 10000,
        'min_hours' => 1,
        'max_hours' => 10,
    ]);
    $addon = QuoteItem::factory()->for($quote)->create(['selectable' => true, 'selected' => false, 'unit_price' => 20000, 'quantity' => 1]);

    $this->withHeader('Idempotency-Key', 'accept-addon')
        ->postJson("/api/quotes/{$quote->public_id}/accept", ['hours' => 3, 'items' => [$addon->public_id]])
        ->assertOk();

    expect($addon->fresh()->selected)->toBeTrue();
});

it('refuses a re-accept that carries different hours than the one already recorded', function () {
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'accepted_by_contact_id' => $project->primaryContact()->id,
        'hours' => 4,
    ]);

    $this->withHeader('Idempotency-Key', 're-accept')
        ->postJson("/api/quotes/{$quote->public_id}/accept", ['hours' => 9])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quote');

    expect($quote->fresh()->hours)->toBe(4);
});

it('refuses to edit a sent quote', function () {
    $quote = Quote::factory()->create(['status' => QuoteStatus::Sent]);

    $this->withHeader('Idempotency-Key', 'edit-sent')
        ->patchJson("/api/quotes/{$quote->public_id}", ['intro' => 'Neu'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quote');
});

it('refuses a quote write to a token without ManageQuotes', function () {
    $project = ClientCase::factory()->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageLeads)->create()))
        ->withHeader('Idempotency-Key', 'quote-forbidden')
        ->postJson("/api/cases/{$project->public_id}/quotes", [])
        ->assertForbidden();
});
