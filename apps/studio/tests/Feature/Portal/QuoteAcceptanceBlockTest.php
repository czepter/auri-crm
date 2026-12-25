<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Jobs\SendMailNotification;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\AcceptQuoteByStudio;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Quotes\Notifications\QuoteAcceptanceConfirmation;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-93: the block above an accepted quote.

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    Storage::fake('documents');
    Bus::fake();
    StudioSettings::query()->first()->update([
        'portal_accept_quotes_enabled' => true,
        'portal_payment_status_enabled' => true,
        'client_register' => 'formal',
        'bank_iban' => 'DE89370400440532013000',
        'tax_number' => '22/123/45678',
    ]);
    Cache::store('redis')->flush();
});

/** @return array{0: ClientCase, 1: Contact, 2: Quote} */
function auric93Quote(int $stages = 2, array $contact = []): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $person = Contact::factory()->create($contact);
    $project->attachContact($person, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'number' => 'AN-2026-93',
        'sent_at' => now(),
        'valid_until' => now()->addDays(14),
        'recipient_contact_id' => $person->id,
    ]);

    for ($index = 0; $index < $stages; $index++) {
        QuotePaymentStage::factory()->for($quote)->create(['percent' => intdiv(100, $stages), 'sort_order' => $index]);
    }

    return [$project, $person, $quote];
}

function auric93Mailed(Contact $contact): bool
{
    return Bus::dispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof QuoteAcceptanceConfirmation && $job->notifiable->is($contact))->isNotEmpty();
}

function auric93Accept(ClientCase $project, Contact $contact): array
{
    return test()->actingAs($contact, 'portal')
        ->followingRedirects()
        ->from("/projekte/{$project->public_id}/angebot")
        ->post("/projekte/{$project->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertOk()
        ->viewData('page')['props']['quote']['acceptance'];
}

function auric93Show(ClientCase $project, Contact $contact): ?array
{
    return test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/angebot")
        ->assertOk()
        ->viewData('page')['props']['quote']['acceptance'];
}

it('confirms the client\'s own acceptance with its date, the mail and nothing to pay per rate', function () {
    $this->travelTo('2026-12-24 10:00:00');
    [$project, $contact] = auric93Quote();

    $block = auric93Accept($project, $contact);

    expect($block)->toMatchArray([
        'on' => '2026-12-24',
        'address' => 'sie',
        'installments' => true,
        'openInvoices' => 0,
        'paymentsHref' => null,
        'justAccepted' => true,
        'mailed' => true,
    ]);
    expect(auric93Mailed($contact))->toBeTrue();
});

it('keeps the date after a reload, without focus or the mail sentence', function () {
    [$project, $contact, $quote] = auric93Quote();
    auric93Accept($project, $contact);

    $block = auric93Show($project, $contact);

    expect($block['on'])->toBe($quote->fresh()->acceptedOn())
        ->and($block['justAccepted'])->toBeFalse()
        ->and($block['mailed'])->toBeFalse();
});

it('shows nothing before the quote is accepted', function () {
    [$project, $contact] = auric93Quote();

    expect(auric93Show($project, $contact))->toBeNull();
});

it('shows the date of a studio acceptance without announcing a mail', function () {
    [$project, $contact, $quote] = auric93Quote();
    app(AcceptQuoteByStudio::class)($quote, User::factory()->create());

    $block = auric93Show($project, $contact);

    expect($block['on'])->toBe($quote->fresh()->acceptedOn())
        ->and($block['justAccepted'])->toBeFalse()
        ->and($block['mailed'])->toBeFalse();
    expect(auric93Mailed($contact))->toBeFalse();
});

it('speaks of one invoice on a quote without rates', function () {
    [$project, $contact] = auric93Quote(stages: 0);

    expect(auric93Accept($project, $contact)['installments'])->toBeFalse();
});

it('points to the payments once an invoice on the project is issued and unpaid', function (bool $capability, ?string $href) {
    [$project, $contact] = auric93Quote();
    auric93Accept($project, $contact);
    StudioSettings::query()->update(['portal_payment_status_enabled' => $capability]);
    Cache::store('redis')->flush();
    $plan = PaymentPlan::query()->where('case_id', $project->id)->first()
        ?? PaymentPlan::factory()->for($project, 'case')->create(['total' => 100_000]);
    $rate = $plan->installments()->first()
        ?? PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100_000, 'due_on' => today()->addWeek()->toDateString(), 'sort_order' => 0]);
    app(IssueInvoice::class)($rate);

    $block = auric93Show($project, $contact);

    expect($block['openInvoices'])->toBe(1)
        ->and($block['paymentsHref'])->toBe($href === null ? null : "/projekte/{$project->public_id}/zahlungen");
})->with([
    'payments visible' => [true, 'zahlungen'],
    'payments hidden' => [false, null],
]);

it('announces the mail while client mail is off, because the confirmation still goes out', function () {
    StudioSettings::query()->update(['mail_clients_enabled' => false]);
    Cache::store('redis')->flush();
    [$project, $contact] = auric93Quote();

    expect(auric93Accept($project, $contact)['mailed'])->toBeTrue();
    expect(auric93Mailed($contact))->toBeTrue();
});

it('addresses one remaining contact as du when the other was erased', function () {
    StudioSettings::query()->update(['client_register' => 'informal']);
    Cache::store('redis')->flush();
    [$project, $contact] = auric93Quote();
    $project->attachContact(Contact::factory()->create(['dsgvo_erased_at' => now()]), CaseContactRole::Partner);

    expect(auric93Accept($project, $contact)['address'])->toBe('du');
});

it('does not announce a mail to a contact without an address', function () {
    [$project, $contact] = auric93Quote(contact: ['email' => null]);

    $block = auric93Accept($project, $contact);

    expect($block['justAccepted'])->toBeTrue()
        ->and($block['mailed'])->toBeFalse();
});

it('reads the date on the studio\'s clock, the same on the booking page', function () {
    StudioSettings::query()->update(['timezone' => 'Europe/Berlin']);
    Cache::store('redis')->flush();
    $this->travelTo('2026-12-24 23:30:00');
    [$project, $contact] = auric93Quote();

    expect(auric93Accept($project, $contact)['on'])->toBe('2026-12-25');
    $booking = $this->get("/projekte/{$project->public_id}")->assertOk()->viewData('page')['props']['project'];
    expect(collect($booking['documents'])->firstWhere('kind', 'quote')['acceptedOn'])->toBe('2026-12-25');
});

it('confirms an acceptance through the share link without project money', function () {
    [$project, $contact, $quote] = auric93Quote();
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 100_000]);
    app(IssueInvoice::class)(PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100_000, 'due_on' => today()->addWeek()->toDateString(), 'sort_order' => 0]));

    $block = $this->followingRedirects()
        ->from("/angebot/{$quote->share_token}/teilen")
        ->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertOk()
        ->viewData('page')['props']['quote']['acceptance'];

    expect($block)->toMatchArray([
        'installments' => true,
        'openInvoices' => null,
        'paymentsHref' => null,
        'justAccepted' => true,
        'mailed' => true,
    ]);
});
