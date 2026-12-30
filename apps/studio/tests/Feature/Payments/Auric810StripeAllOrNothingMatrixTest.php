<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Notifications\Jobs\SendMailNotification;
use App\Notifications\Models\InAppNotification;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\Studio\StripePaymentConflict;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Cache::store('redis')->flush();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    StudioSettings::query()->first()->update([
        'bank_account_holder' => 'Studio Nordlicht',
        'bank_iban' => 'DE89370400440532013000',
        'bank_bic' => 'COBADEFFXXX',
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
        'portal_payment_status_enabled' => true,
    ]);
    Cache::store('redis')->flush();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/**
 * @param  list<int>  $amounts
 * @return array{0: ClientCase, 1: Contact, 2: PaymentPlan, 3: list<PaymentInstallment>, 4: list<Invoice>}
 */
function auric810Setup(array $amounts = [50_000], string $vatMode = 'standard', int $vatRate = 1900): array
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    app(UpdateStudioSetting::class)('vat_rate', $vatMode === 'small_business' ? 0 : $vatRate, null);

    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-810']);
    $grossTotal = array_sum($amounts);
    $net = $vatMode === 'small_business' ? $grossTotal : (int) round($grossTotal * 10_000 / (10_000 + $vatRate));
    $quote->items()->create(['title' => 'Hochzeitsreportage', 'quantity' => 1, 'unit_price' => $net, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $dates = array_map(fn (int $i) => sprintf('2026-08-%02d', 22 + $i), array_keys($amounts));
    $plan = app(CreatePaymentPlan::class)($project, $grossTotal, $dates);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $invoices = [];

    foreach ($amounts as $index => $amount) {
        $rates[$index]->update(['amount' => $amount, 'quote_id' => $quote->id]);
        $invoices[] = app(IssueInvoice::class)($rates[$index]->fresh());
    }

    return [
        $project->fresh(),
        $contact->fresh(),
        $plan->fresh(),
        $rates->map(fn (PaymentInstallment $r) => $r->fresh())->all(),
        $invoices,
    ];
}

/** @return array{status: int, body: array<string, mixed>} */
function auric810Session(string $id, string $status = 'open', string $paymentStatus = 'unpaid', int $amountTotal = 50_000, string $intent = 'pi_810_1'): array
{
    return [
        'status' => 200,
        'body' => [
            'id' => $id,
            'object' => 'checkout.session',
            'url' => "https://checkout.stripe.com/c/pay/{$id}",
            'status' => $status,
            'payment_status' => $paymentStatus,
            'amount_total' => $amountTotal,
            'mode' => 'payment',
            'payment_intent' => $intent,
        ],
    ];
}

function auric810Webhook(string $type, string $sessionId, int $amountTotal = 50_000, string $intent = 'pi_810_wh', string $paymentStatus = 'paid'): void
{
    $job = new ProcessStripeWebhookEvent([
        'id' => 'evt_810_'.uniqid(),
        'type' => $type,
        'data' => [
            'object' => [
                'id' => $sessionId,
                'payment_status' => $paymentStatus,
                'payment_intent' => $intent,
                'amount_total' => $amountTotal,
            ],
        ],
    ]);
    app()->call([$job, 'handle']);
}

function auric810RecordManual($test, string $channel, PaymentInstallment $installment, int $amount, string $reference = 'UEB-810', string $method = 'transfer'): void
{
    $admin = staffMember(StaffRole::Admin);

    if ($channel === 'studio') {
        useSurface(Surface::ADMIN);
        $test->actingAs($admin, 'staff')
            ->post("/raten/{$installment->public_id}/bezahlt", [
                'paid_on' => '2026-08-20',
                'method' => $method,
                'reference' => $reference,
                'amount' => $amount,
            ]);
    } elseif ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        $test->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-810-'.uniqid())
            ->postJson("/api/payment-installments/{$installment->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => $method,
                'reference' => $reference,
                'amount' => $amount,
            ]);
        useSurface(Surface::ADMIN);
    } else {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
        CrmServer::tool($tool, [
            'installment' => $installment->public_id,
            'paid_on' => '2026-08-20',
            'method' => $method,
            'reference' => $reference,
            'amount' => $amount,
        ]);
        useSurface(Surface::ADMIN);
    }
}

// K1-1: Unbezahlte Einzelraten-Rechnung -> Stripe für vollen Betrag im Portal angeboten & Checkout erstellt
it('K1-1: offers Stripe Checkout for the full unpaid invoice amount in portal overview, invoice page, and server action', function () {
    [$project, $contact, , [$r1], [$inv1]] = auric810Setup([50_000]);

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $invoicePage = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($overview['plan']['installments'][0]['stripePayable'])->toBeTrue()
        ->and($invoicePage['payInstallmentId'])->toBe($r1->public_id);

    $fake = new FakeStripeHttpClient([auric810Session('cs_k1_full', amountTotal: 50_000)]);
    ApiRequestor::setHttpClient($fake);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_k1_full');

    expect($fake->requests[0]['params']['line_items'][0]['price_data']['unit_amount'])->toBe(50_000);
});

// K1-2: Nach manueller Teilzahlung kein Stripe mehr im Portal und serverseitig blockiert
it('K1-2: removes Stripe option and blocks Checkout start on server once a manual partial payment is recorded on the invoice', function () {
    [$project, $contact, , [$r1], [$inv1]] = auric810Setup([50_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-PART', amount: 20_000);

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $invoicePage = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($overview['plan']['installments'][0]['stripePayable'])->toBeFalse()
        ->and($invoicePage['payInstallmentId'])->toBeNull();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertNotFound();

    expect(fn () => app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel'))
        ->toThrow(ValidationException::class);
});

// K1-3: Raten mit eigener Rechnung zählen je Rechnung (manuelle Zahlung auf RE-1 lässt Stripe für RE-2 offen)
it('K1-3: scopes the all-or-nothing rule per invoice so a manual payment on invoice 1 keeps Stripe available on invoice 2', function () {
    [$project, $contact, , [$r1, $r2], [$inv1, $inv2]] = auric810Setup([30_000, 70_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-R1', amount: 15_000);

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $rows = collect($overview['plan']['installments'])->keyBy('id');
    expect($rows[$r1->public_id]['stripePayable'])->toBeFalse()
        ->and($rows[$r2->public_id]['stripePayable'])->toBeTrue();

    $inv1Page = $this->actingAs($contact, 'portal')->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")->viewData('page')['props'];
    $inv2Page = $this->actingAs($contact, 'portal')->get("/projekte/{$project->public_id}/zahlungen/{$inv2->public_id}")->viewData('page')['props'];

    expect($inv1Page['payInstallmentId'])->toBeNull()
        ->and($inv2Page['payInstallmentId'])->toBe($r2->public_id);
});

// K1-4: #480-Mischrechnung mit 2 Positionen/Raten auf einer Rechnung -> kein Teil-Stripe auf einzelne Rate
it('K1-4: refuses Stripe Checkout for a single installment on a multi-installment #480 invoice where the installment is less than the full invoice amount', function () {
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-MIX']);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-08-22', '2026-08-28']);
    [$r1, $r2] = $plan->installments()->orderBy('sort_order')->get()->all();
    $r1->update(['amount' => 35_700, 'quote_id' => $quote->id]);
    $r2->update(['amount' => 83_300, 'quote_id' => $quote->id]);

    $mixed = app(IssueInvoice::class)->positions($contact, $project, [
        ['installment' => $r1->fresh(), 'title' => 'Anzahlung'],
        ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
    ], '2026-08-22');

    useSurface(Surface::PORTAL);
    $invoicePage = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$mixed->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($invoicePage['payInstallmentId'])->toBeNull();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertNotFound();

    expect(fn () => app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel'))
        ->toThrow(ValidationException::class);
});

// K2-1: Manuelle Buchung (Studio, API, MCP) lässt offene Stripe-Checkout-Session ablaufen und setzt expired_at
it('K2-1: expires open Stripe Checkout Sessions when recording a manual payment across Studio, API, and MCP', function (string $channel) {
    [, , , [$r1]] = auric810Setup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_k2_open', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    $expireFake = new FakeStripeHttpClient([
        auric810Session('cs_k2_open', 'open', 'unpaid', 50_000),
        auric810Session('cs_k2_open', 'expired', 'unpaid', 50_000),
    ]);
    ApiRequestor::setHttpClient($expireFake);

    // API requires exactAmount -> pass 50_000; Studio/MCP can also do partial -> pass 20_000 on studio, 50_000 on api/mcp.
    $payAmount = $channel === 'studio' ? 20_000 : 50_000;
    auric810RecordManual($this, $channel, $r1->fresh(), $payAmount, 'UEB-K2-1');

    expect((int) $r1->fresh()->paid_amount)->toBe($payAmount)
        ->and($expireFake->requests)->toHaveCount(2)
        ->and($expireFake->requests[0]['method'])->toBe('get')
        ->and($expireFake->requests[1]['method'])->toBe('post')
        ->and($expireFake->requests[1]['url'])->toContain('/v1/checkout/sessions/cs_k2_open/expire')
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_k2_open')->sole()->expired_at)->not->toBeNull();

    // A second manual payment (remainder on studio) must not call Stripe again because cs_k2_open is already marked expired.
    if ($channel === 'studio') {
        $secondFake = new FakeStripeHttpClient([]);
        ApiRequestor::setHttpClient($secondFake);
        app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-K2-1-REST', amount: 30_000);
        expect((int) $r1->fresh()->paid_amount)->toBe(50_000)
            ->and($secondFake->requests)->toBeEmpty();
    }
})->with(['studio', 'api', 'mcp']);

// K2-2: Laufende Stripe-Zahlung (SEPA in-flight) oder bereits bezahlte Session -> manuelle Buchung (Studio, API, MCP) wird abgelehnt
it('K2-2: refuses manual payment across Studio, API, and MCP when a Stripe Checkout Session is already complete (SEPA in-flight or paid)', function (string $channel, string $paymentStatus) {
    [, , , [$r1]] = auric810Setup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_k2_inflight', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        auric810Session('cs_k2_inflight', 'complete', $paymentStatus, 50_000),
    ]));

    $admin = staffMember(StaffRole::Admin);

    if ($channel === 'studio') {
        useSurface(Surface::ADMIN);
        $this->actingAs($admin, 'staff')
            ->post("/raten/{$r1->public_id}/bezahlt", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'reference' => 'UEB-BLOCKED',
                'amount' => 50_000,
            ])
            ->assertSessionHasErrors('installment');
    } elseif ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-810-k2-2-'.uniqid())
            ->postJson("/api/payment-installments/{$r1->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'reference' => 'UEB-BLOCKED',
                'amount' => 50_000,
            ])
            ->assertUnprocessable();
        useSurface(Surface::ADMIN);
    } else {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
        CrmServer::tool($tool, [
            'installment' => $r1->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'reference' => 'UEB-BLOCKED',
            'amount' => 50_000,
        ])->assertHasErrors();
        useSurface(Surface::ADMIN);
    }

    expect((int) $r1->fresh()->paid_amount)->toBe(0)
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced);
})->with(['studio', 'api', 'mcp'])->with(['unpaid', 'paid']);

// K2-3: Stripe-API-Fehler beim Ablaufenlassen -> manuelle Buchung wird sicherheitshalber abgelehnt
it('K2-3: refuses manual payment when an open Stripe Checkout Session cannot be safely expired', function () {
    [, , , [$r1]] = auric810Setup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_k2_err', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        auric810Session('cs_k2_err', 'open', 'unpaid', 50_000),
        ['status' => 500, 'body' => ['error' => ['message' => 'Stripe temporary outage', 'type' => 'api_error']]],
    ]));

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-ERR', amount: 20_000))
        ->toThrow(ValidationException::class);

    expect((int) $r1->fresh()->paid_amount)->toBe(0)
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced);
});

// K2-4: Spät eintreffendes Stripe-Geld trotz manueller Teilzahlung (auch wenn <= Restbetrag!) -> nicht anwenden, Referenz speichern, Studio benachrichtigen
it('K2-4: records late Stripe payment as unapplied conflict with reference and studio notice even when amount fits remaining after manual partial payment', function (string $via) {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, $plan, [$r1]] = auric810Setup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_k2_late', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Expire open session during manual 200 EUR partial payment.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        auric810Session('cs_k2_late', 'open', 'unpaid', 50_000),
        auric810Session('cs_k2_late', 'expired', 'unpaid', 50_000),
    ]));
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-K2-4', actor: $admin, amount: 20_000);

    // Late Stripe payment arrives anyway — even if it equals remaining (300 EUR), AURIC-810 forbids mixing!
    if ($via === 'webhook') {
        auric810Webhook('checkout.session.completed', 'cs_k2_late', 30_000, 'pi_k2_late_300');
    } else {
        useSurface(Surface::PORTAL);
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([
            auric810Session('cs_k2_late', 'complete', 'paid', 30_000, 'pi_k2_late_300'),
        ]));
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_k2_late")
            ->assertOk();
    }

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_k2_late')->sole();
    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_k2_late_300')
        ->and($settlement->amount)->toBe(30_000)
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $r1->fresh()->paid_amount)->toBe(20_000)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-K2-4')
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(30_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);

    Bus::assertDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StripePaymentConflict);
})->with(['webhook', 'return']);

// K3-1: Ist über Stripe bezahlt, lässt sich keine manuelle Zahlung dazubuchen (Studio, API, MCP)
it('K3-1: blocks manual payment booking across Studio, API, and MCP once the invoice is settled via Stripe', function (string $channel) {
    [, , , [$r1], [$inv1]] = auric810Setup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_k3_paid', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    auric810Webhook('checkout.session.completed', 'cs_k3_paid', 50_000, 'pi_k3_paid');

    expect(InvoiceRowData::fromModel($inv1->fresh(['installments.stripeCheckoutSettlements', 'creditNotes', 'views', 'contact', 'case']))->openInstallments)
        ->toBeEmpty();

    $admin = staffMember(StaffRole::Admin);

    if ($channel === 'studio') {
        useSurface(Surface::ADMIN);
        $this->actingAs($admin, 'staff')
            ->post("/raten/{$r1->public_id}/bezahlt", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'reference' => 'UEB-AFTER-STRIPE',
            ])
            ->assertSessionHasErrors('installment');
    } elseif ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-810-k3-'.uniqid())
            ->postJson("/api/payment-installments/{$r1->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'reference' => 'UEB-AFTER-STRIPE',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('installment');
        useSurface(Surface::ADMIN);
    } else {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
        CrmServer::tool($tool, [
            'installment' => $r1->public_id,
            'paid_on' => '2026-08-20',
            'method' => 'transfer',
            'reference' => 'UEB-AFTER-STRIPE',
        ])->assertHasErrors();
        useSurface(Surface::ADMIN);
    }

    expect((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and($r1->fresh()->payment_reference)->toBe('pi_k3_paid');
})->with(['studio', 'api', 'mcp']);

// K4-1: Storno (Korrektur) -> stornierte Rechnung kein Stripe, Ersatzrechnung voll über Stripe zahlbar; spätes Stripe-Geld auf stornierter Session -> Konflikt
it('K4-1: blocks Stripe on cancelled invoice, allows full Stripe on replacement invoice, and records late payment on cancelled session as conflict', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, $plan, [$r1], [$inv1]] = auric810Setup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        auric810Session('cs_k4_old', 'open', 'unpaid', 50_000),
        auric810Session('cs_k4_old', 'open', 'unpaid', 50_000),
        auric810Session('cs_k4_old', 'expired', 'unpaid', 50_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Adresse korrigiert', actor: $admin);

    $replacement = $plan->fresh()->installments()->whereNull('cancelled_at')->sole();
    $invNew = app(IssueInvoice::class)($replacement);

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertNotFound();

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_k4_new', 'open', 'unpaid', 50_000)]));
    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$replacement->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_k4_new');

    // Late Stripe settlement on cancelled cs_k4_old still records conflict and notifies Studio.
    auric810Webhook('checkout.session.completed', 'cs_k4_old', 50_000, 'pi_k4_cancelled_late');

    $conflict = StripeCheckoutSettlement::query()->where('session_id', 'cs_k4_old')->sole();
    expect($conflict->applied)->toBeFalse()
        ->and($conflict->payment_intent_id)->toBe('pi_k4_cancelled_late')
        ->and($invNew->fresh()->isPaid())->toBeFalse()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// K4-2 (M1-Beweis): Neue Rechnung mit zwei nacheinander bezahlten Checkout-Sessions -> höchstens 1 applied Settlement -> Gutschrift & SettlePaymentPlan erzeugen exakt 1 Refund (M1 ausgeschlossen)
it('K4-2 (M1 proof): guarantees at most one applied Stripe settlement on a new invoice even when two Checkout Sessions are both paid, so refunds never split across two PIs', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1], [$inv1]] = auric810Setup([50_000]);

    // Session 1 (SEPA) fails asynchronously, so Session 2 (Card) is legitimately opened for full 500 EUR.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([auric810Session('cs_m1_sepa', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    auric810Webhook('checkout.session.async_payment_failed', 'cs_m1_sepa', 50_000, 'pi_m1_sepa', 'unpaid');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        auric810Session('cs_m1_card', 'open', 'unpaid', 50_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Both end up paid (card settles first, late SEPA arrives anyway).
    auric810Webhook('checkout.session.completed', 'cs_m1_card', 50_000, 'pi_m1_card');
    auric810Webhook('checkout.session.async_payment_succeeded', 'cs_m1_sepa', 50_000, 'pi_m1_sepa');

    $applied = StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->where('applied', true)->get();
    $conflicts = StripeCheckoutSettlement::query()->where('payment_installment_id', $r1->id)->where('applied', false)->get();

    expect($applied)->toHaveCount(1)
        ->and($applied->sole()->payment_intent_id)->toBe('pi_m1_card')
        ->and($conflicts)->toHaveCount(1)
        ->and($conflicts->sole()->payment_intent_id)->toBe('pi_m1_sepa');

    // Full credit note via SettlePaymentPlan hits Stripe exactly once against pi_m1_card with a single idempotency key.
    $refundFake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_m1_single', 'object' => 'refund', 'amount' => 50_000, 'payment_intent' => 'pi_m1_card']],
    ]);
    ApiRequestor::setHttpClient($refundFake);

    app(SettlePaymentPlan::class)($plan->fresh(), [$r1->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin);

    expect($refundFake->requests)->toHaveCount(1)
        ->and($refundFake->requests[0]['params'])->toMatchArray(['payment_intent' => 'pi_m1_card', 'amount' => 50_000])
        ->and($inv1->fresh()->creditNotes()->sole()->stripe_refund_id)->toBe('re_m1_single');
});

// K4-3: Schlussrechnung + § 19 & 19 % USt + zwei Angebote -> je Rechnung unabhängig
it('K4-3: keeps Stripe eligibility independent per invoice across two accepted quotes (§19 and 19% VAT) and final invoice', function () {
    [$project, $contact, $plan, [$rA1, $rA2], [$invA1, $invA2]] = auric810Setup([30_000, 70_000], 'small_business', 0);

    // Second accepted quote under standard 19% VAT.
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $quoteB = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-810-B']);
    $quoteB->items()->create(['title' => 'Nachtrag 19%', 'quantity' => 1, 'unit_price' => 50_000, 'sort_order' => 0]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan->increment('total', 59_500);
    $rB = $plan->installments()->create([
        'amount' => 59_500,
        'due_on' => '2026-08-25',
        'quote_id' => $quoteB->id,
        'sort_order' => 2,
    ]);
    $invB = app(IssueInvoice::class)($rB->fresh());

    // Manual full payment on A's deposit (RE-1), manual partial payment on A's final invoice (RE-2) -> B's 19% invoice (RE-3) stays Stripe-payable!
    app(MarkInstallmentPaid::class)($rA1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-A1');
    app(MarkInstallmentPaid::class)($rA2->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-A2-PART', amount: 20_000);

    expect($invA2->fresh()->was_final)->toBeTrue()
        ->and($invB->fresh()->was_final)->toBeTrue();

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $rows = collect($overview['plan']['installments'])->keyBy('id');
    expect($rows[$rA1->public_id]['stripePayable'])->toBeFalse()
        ->and($rows[$rA2->public_id]['stripePayable'])->toBeFalse()
        ->and($rows[$rB->public_id]['stripePayable'])->toBeTrue();
});

// K4-4: Zwei offene Tabs (Portal hat Zahlungsseite geladen, Studio bucht dazwischen manuell -> Portal-Klick auf Jetzt zahlen abgelehnt)
it('K4-4: rejects stale portal checkout tab after studio books a manual partial payment in another tab', function () {
    [$project, $contact, , [$r1]] = auric810Setup([50_000]);

    // Tab A loads portal payments page while invoice is still unpaid (Stripe offered).
    useSurface(Surface::PORTAL);
    $before = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];
    expect($before['plan']['installments'][0]['stripePayable'])->toBeTrue();

    // Tab B (Studio) books a manual partial payment in the meantime.
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-TAB-B', amount: 10_000);

    // Tab A clicks the stale "Jetzt zahlen" button -> server refuses under lock, no Stripe session created.
    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertNotFound();

    expect($fake->requests)->toBeEmpty()
        ->and($r1->fresh()->stripe_checkout_session_id)->toBeNull();
});

// K6-1: Portal und PDF zeigen dieselben Beträge/Abzüge/USt, und der Stripe-Button verschwindet bei Teilzahlung und Stripe-Zahlung
it('K6-1: keeps Portal invoice page and rendered PDF identical in figures and toggles Stripe pay button cleanly across states', function () {
    [$project, $contact, , [$r1, $r2], [$inv1, $inv2]] = auric810Setup([35_700, 83_300], 'standard', 1900);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-DEP');

    // Final invoice (833,00 EUR) unpaid: Portal and PDF match, Stripe button present.
    useSurface(Surface::PORTAL);
    $portalUnpaid = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv2->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $pdfUnpaid = app(RenderInvoicePdf::class)->forInvoice($inv2->fresh(['items.installment', 'installments', 'contact', 'case', 'creditNotes']));

    expect($portalUnpaid['payInstallmentId'])->toBe($r2->public_id)
        ->and($portalUnpaid['invoice']['summaryRows'])->toContain(['Gesamtbetrag', DocumentMergeData::money(83_300), true])
        ->and($pdfUnpaid)->toContain(DocumentMergeData::money(83_300))
        ->and($pdfUnpaid)->toContain($inv1->number);

    // Manual partial payment on final invoice: Portal & PDF still show identical invoice figures, Stripe button disappears.
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-PART-2', amount: 30_000);

    $portalPartial = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv2->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $pdfPartial = app(RenderInvoicePdf::class)->forInvoice($inv2->fresh(['items.installment', 'installments', 'contact', 'case', 'creditNotes']));

    expect($portalPartial['payInstallmentId'])->toBeNull()
        ->and($portalPartial['invoice']['statusLabel'])->toBe('Teilzahlung')
        ->and($portalPartial['invoice']['summaryRows'])->toContain(['Gesamtbetrag', DocumentMergeData::money(83_300), true])
        ->and($pdfPartial)->toContain(DocumentMergeData::money(83_300));
});
