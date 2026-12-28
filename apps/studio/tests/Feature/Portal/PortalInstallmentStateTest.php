<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-94: the portal calls money open once the studio issued the invoice for it.

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    Storage::fake('documents');
    Bus::fake();
    StudioSettings::query()->first()->update([
        'portal_payment_status_enabled' => true,
        'portal_accept_quotes_enabled' => true,
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
        'bank_iban' => 'DE89370400440532013000',
        'tax_number' => '22/123/45678',
    ]);
    Cache::store('redis')->flush();
});

/** @return array{0: ClientCase, 1: Contact, 2: PaymentInstallment, 3: PaymentInstallment} */
function auric94Plan(string $firstDue = '+3 days'): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 300_000]);
    $first = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 80_000, 'due_on' => today()->modify($firstDue)->toDateString(), 'sort_order' => 0]);
    $last = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 220_000, 'due_on' => today()->addMonths(3)->toDateString(), 'sort_order' => 1]);

    return [$project, $contact, $first, $last];
}

function auric94Payments(ClientCase $project, Contact $contact): array
{
    return test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];
}

function auric94Project(ClientCase $project, Contact $contact): array
{
    return test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props']['project'];
}

it('shows a rate without an invoice as planned, before its date and after it', function (string $due) {
    [$project, $contact, $first] = auric94Plan($due);

    $props = auric94Payments($project, $contact);

    expect(collect($props['plan']['installments'])->pluck('portalState')->all())->toBe(['planned', 'planned'])
        ->and($props['plan']['installments'][0]['amount'])->toBe(80_000)
        ->and($props['plan']['installments'][0]['dueOn'])->toBe($first->due_on->format('Y-m-d'))
        ->and($props['plan']['openTotal'])->toBe(0)
        ->and($props['plan']['paidTotal'])->toBe(0)
        ->and($props['payableIds'])->toBe([]);

    $page = auric94Project($project, $contact);
    expect($page['payments']['openTotal'])->toBe(0)
        ->and(collect($page['steps'])->pluck('kind')->all())->not->toContain('installment');
})->with(['before the date' => '+3 days', 'after the date' => '-10 days']);

it('calls a rate open once its invoice is issued, sent or not', function () {
    [$project, $contact, $first] = auric94Plan();

    $invoice = app(IssueInvoice::class)($first);
    expect($invoice->fresh()->sent_at)->toBeNull();

    $props = auric94Payments($project, $contact);

    expect(collect($props['plan']['installments'])->pluck('portalState')->all())->toBe(['open', 'planned'])
        ->and($props['plan']['openTotal'])->toBe(80_000)
        ->and($props['payableIds'])->toBe([$first->public_id]);
});

it('calls an issued rate overdue once its date has passed', function () {
    [$project, $contact, $first] = auric94Plan();
    app(IssueInvoice::class)($first);
    $this->travelTo($first->fresh()->payableOn()->addDay()->setTime(10, 0));

    $steps = auric94Project($project, $contact)['steps'];

    expect(auric94Payments($project, $contact)['plan']['installments'][0]['portalState'])->toBe('overdue')
        ->and($steps[0]['kind'])->toBe('installment')
        ->and($steps[0]['overdue'])->toBeTrue();
});

it('keeps an invoice draft out of the portal', function () {
    [$project, $contact, $first] = auric94Plan();
    InvoiceDraft::query()->create(['case_id' => $project->id, 'contact_id' => $contact->id, 'payload' => ['installments' => [$first->public_id]]]);

    $props = auric94Payments($project, $contact);

    expect(collect($props['plan']['installments'])->pluck('portalState')->all())->toBe(['planned', 'planned'])
        ->and(collect($props['plan']['installments'])->pluck('invoiceId')->filter()->all())->toBe([])
        ->and($props['plan']['openTotal'])->toBe(0);
});

it('puts a rate back to planned when its invoice is cancelled and not yet replaced', function () {
    [$project, $contact, $first] = auric94Plan();
    $invoice = app(IssueInvoice::class)($first);

    app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Correction, 'Falscher Betrag');

    $rows = collect(auric94Payments($project, $contact)['plan']['installments']);
    $replacement = PaymentInstallment::query()->where('awaits_invoice', true)->sole();

    expect($rows->firstWhere('id', $first->public_id)['portalState'])->toBe('cancelled')
        ->and($rows->firstWhere('id', $replacement->public_id)['portalState'])->toBe('planned')
        ->and(auric94Payments($project, $contact)['plan']['openTotal'])->toBe(0);

    app(IssueInvoice::class)($replacement);

    $props = auric94Payments($project, $contact);
    expect(collect($props['plan']['installments'])->firstWhere('id', $replacement->public_id)['portalState'])->toBe('open')
        ->and($props['plan']['openTotal'])->toBe(80_000);
});

it('counts a part payment as paid and leaves the rest of an uninvoiced rate out of the open total', function () {
    [$project, $contact, $first] = auric94Plan('-5 days');

    app(MarkInstallmentPaid::class)($first, SettledVia::Transfer, today()->toDateString(), null, amount: 30_000);

    $props = auric94Payments($project, $contact);

    expect($props['plan']['installments'][0]['portalState'])->toBe('planned')
        ->and($props['plan']['installments'][0]['paidAmount'])->toBe(30_000)
        ->and($props['plan']['installments'][0]['doubleBilling'])->toBeNull()
        ->and($props['plan']['installments'][0]['covered'])->toBeFalse()
        ->and($props['plan']['paidTotal'])->toBe(30_000)
        ->and($props['plan']['openTotal'])->toBe(0)
        ->and($props['payableIds'])->toBe([]);
});

it('refuses the checkout of a planned rate on the server', function () {
    [$project, $contact, $first] = auric94Plan('-5 days');

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$first->public_id}/jetzt-zahlen")
        ->assertNotFound();

    expect($first->fresh()->stripe_checkout_session_id)->toBeNull();
});
