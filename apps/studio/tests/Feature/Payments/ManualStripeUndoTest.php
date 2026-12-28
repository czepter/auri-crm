<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\MergeDataSnapshot;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('allows undoing and re-recording a manually recorded Stripe payment from Studio, API and MCP', function (string $channel) {
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment)->fresh();
    $admin = staffMember(StaffRole::Admin);

    if ($channel === 'studio') {
        $this->actingAs($admin, 'staff')
            ->post("/raten/{$installment->public_id}/bezahlt", [
                'paid_on' => '2026-08-10',
                'method' => 'stripe',
                'reference' => 'MAN-STRIPE-1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    } elseif ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-800-api-manual-stripe')
            ->postJson("/api/payment-installments/{$installment->public_id}/paid", [
                'paid_on' => '2026-08-10',
                'method' => 'stripe',
                'reference' => 'MAN-STRIPE-1',
            ])
            ->assertOk();
        useSurface(Surface::ADMIN);
    } else {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));

        CrmServer::tool($tool, [
            'installment' => $installment->public_id,
            'paid_on' => '2026-08-10',
            'method' => 'stripe',
            'reference' => 'MAN-STRIPE-1',
        ])->assertOk();
        useSurface(Surface::ADMIN);
    }

    expect($installment->fresh()->settled_via)->toBe(SettledVia::Stripe)
        ->and($installment->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($installment->fresh()))->toBeTrue()
        ->and(InvoiceDetailData::fromModel($invoice->fresh())->undoablePaymentId)->toBe($installment->public_id);

    // Undo and re-record with a corrected date.
    $this->actingAs($admin, 'staff')
        ->delete("/raten/{$installment->public_id}/bezahlt")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $installment->fresh()->paid_amount)->toBe(0);

    $this->actingAs($admin, 'staff')
        ->post("/raten/{$installment->public_id}/bezahlt", [
            'paid_on' => '2026-08-14',
            'method' => 'stripe',
            'reference' => 'MAN-STRIPE-2',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($installment->fresh()->paid_on?->toDateString())->toBe('2026-08-14')
        ->and($installment->fresh()->payment_reference)->toBe('MAN-STRIPE-2');
})->with(['studio', 'api', 'mcp']);

it('keeps genuine Stripe Checkout locked while allowing undo and credit note without Stripe API on manual Stripe across Schlussrechnung, Storno, Teilzahlung, §19/USt and two quotes', function (string $vatMode) {
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    app(UpdateStudioSetting::class)('portal_payment_status_enabled', true, null);

    $quoteA = auric444cQuote($project, $vatMode === 'small_business' ? 119_000 : 100_000, $vatMode === 'small_business' ? 0 : 1900);
    $quoteB = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);

    $plan = app(CreatePaymentPlan::class)($project, 172_500, ['2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01']);
    [$rCheckout, $rPartial, $rFinal, $rQuoteB] = $plan->installments()->get()->all();
    $rCheckout->update(['amount' => 35_700, 'quote_id' => $quoteA->id]);
    $rPartial->update(['amount' => 40_000, 'quote_id' => $quoteA->id]);
    $rFinal->update(['amount' => 43_300, 'quote_id' => $quoteA->id]);
    $rQuoteB->update(['amount' => 53_500, 'quote_id' => $quoteB->id]);

    $invCheckout = app(IssueInvoice::class)($rCheckout->fresh())->fresh();
    $invPartial = app(IssueInvoice::class)($rPartial->fresh())->fresh();
    $invFinal = app(IssueInvoice::class)($rFinal->fresh())->fresh(); // Schlussrechnung
    $invQuoteB = app(IssueInvoice::class)($rQuoteB->fresh())->fresh();

    // Freeze PDF + snapshot on Schlussrechnung.
    $pdfPath = "invoices/{$invFinal->tenant_id}/{$invFinal->public_id}.pdf";
    app(RenderInvoicePdf::class)->forInvoice($invFinal->fresh(), snapshotPath: $pdfPath);
    Storage::disk('documents')->put($pdfPath, '%PDF-1.4 frozen-800');
    $invFinal->update(['pdf_path' => $pdfPath, 'sent_at' => now()]);
    $frozenPdf = Storage::disk('documents')->get($pdfPath);
    $frozenSnapshot = Storage::disk('documents')->get(MergeDataSnapshot::pathFor($pdfPath));

    // Genuine Stripe Checkout on rCheckout -> locked.
    app(MarkInstallmentPaid::class)($rCheckout->fresh(), SettledVia::Stripe, '2026-08-10', 'pi_live_800', checkoutSessionId: 'cs_live_800');
    // Manual Stripe partial on rPartial -> undoable.
    app(MarkInstallmentPaid::class)($rPartial->fresh(), SettledVia::Stripe, '2026-08-11', 'MAN-PART', amount: 15_000);
    // Manual Stripe full on Schlussrechnung rFinal -> undoable and re-recordable.
    app(MarkInstallmentPaid::class)($rFinal->fresh(), SettledVia::Stripe, '2026-08-12', 'MAN-FINAL');
    // Manual Stripe on quote B rate -> undoable then Storno possible.
    app(MarkInstallmentPaid::class)($rQuoteB->fresh(), SettledVia::Stripe, '2026-08-12', 'MAN-B');

    $admin = staffMember(StaffRole::Admin);

    // Genuine Stripe checkout refuses undo and exposes no undoablePaymentId.
    expect(InvoiceDetailData::fromModel($invCheckout->fresh())->undoablePaymentId)->toBeNull();
    $this->actingAs($admin, 'staff')
        ->delete("/raten/{$rCheckout->public_id}/bezahlt")
        ->assertSessionHasErrors('installment');
    expect($rCheckout->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);

    // Undo partial manual Stripe, undo + Storno quote B manual Stripe, undo + re-record Schlussrechnung with new date.
    $this->actingAs($admin, 'staff')->delete("/raten/{$rPartial->public_id}/bezahlt")->assertSessionHasNoErrors();
    $this->actingAs($admin, 'staff')->delete("/raten/{$rQuoteB->public_id}/bezahlt")->assertSessionHasNoErrors();
    app(CancelInvoice::class)($invQuoteB->fresh(), CancellationKind::Void, 'Entfällt');

    $this->actingAs($admin, 'staff')->delete("/raten/{$rFinal->public_id}/bezahlt")->assertSessionHasNoErrors();
    $this->actingAs($admin, 'staff')->post("/raten/{$rFinal->public_id}/bezahlt", [
        'paid_on' => '2026-08-18',
        'method' => 'stripe',
        'reference' => 'MAN-FINAL-2',
    ])->assertSessionHasNoErrors();

    // Credit note on manual Stripe invoice must NOT call Stripe refunds API.
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    $creditNote = app(IssueCreditNote::class)($invFinal->fresh(), 10_000, 'Nachlass');
    expect($creditNote->stripe_refund_id)->toBeNull()
        ->and($fake->requests)->toBeEmpty();

    // Frozen PDF + snapshot untouched; Studio, Portal and CSV consistent.
    expect(Storage::disk('documents')->get($pdfPath))->toBe($frozenPdf)
        ->and(Storage::disk('documents')->get(MergeDataSnapshot::pathFor($pdfPath)))->toBe($frozenSnapshot)
        ->and($invFinal->was_final)->toBeTrue();

    $studio = PaymentPlanData::fromModel($plan->fresh('installments'));
    $portal = PortalPaymentPlanData::forCase($project->fresh());

    expect($studio->total)->toBe(119_000)
        ->and($studio->openTotal)->toBe(40_000)
        ->and($portal->total)->toBe(119_000)
        ->and($portal->paidTotal)->toBe(79_000)
        ->and($portal->openTotal)->toBe(40_000);

    $csv = $this->actingAs($admin, 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();

    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();

    expect($rows[$invCheckout->number][8])->toBe('10.08.2026')
        ->and($rows[$invPartial->number][8])->toBe('')
        ->and($rows[$invFinal->number][8])->toBe('18.08.2026')
        ->and($rows[$invQuoteB->number][9])->toBe('Storniert');
})->with(['standard', 'small_business']);

it('backfills only provably genuine legacy Stripe Checkout settlements and leaves open-checkout manual Stripe bookings undoable, creditable and able to receive later checkout settlement', function () {
    $project = bookedContactProject();
    auric444cQuote($project, 100_000, 1900);
    $plan = app(CreatePaymentPlan::class)($project, 120_000, ['2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01']);
    [$legacy, $openPartial, $openManualFull, $openStaffPi] = $plan->installments()->orderBy('sort_order')->get()->all();
    $admin = staffMember(StaffRole::Admin);

    $invManual = app(IssueInvoice::class)($openManualFull->fresh())->fresh();

    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    $expireResponses = fn (string $id) => [
        ['status' => 200, 'body' => ['id' => $id, 'object' => 'checkout.session', 'status' => 'open', 'payment_status' => 'unpaid']],
        ['status' => 200, 'body' => ['id' => $id, 'object' => 'checkout.session', 'status' => 'expired', 'payment_status' => 'unpaid']],
    ];

    // 1. Genuine pre-v0.28.0 Checkout payment: paid via MarkInstallmentPaid without actor (no settlement row yet).
    $legacy->update(['stripe_checkout_session_id' => 'cs_legacy_800']);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient($expireResponses('cs_legacy_800')));
    app(MarkInstallmentPaid::class)($legacy->fresh(), SettledVia::Stripe, '2026-08-01', 'pi_legacy_800');

    // 2. Open Checkout session + manual partial Stripe booking before update.
    $openPartial->update(['stripe_checkout_session_id' => 'cs_open_partial']);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient($expireResponses('cs_open_partial')));
    app(MarkInstallmentPaid::class)($openPartial->fresh(), SettledVia::Stripe, '2026-08-02', 'MAN-PART', actor: $admin, amount: 10_000);

    // 3. Open Checkout session + manual full Stripe booking with non-pi reference.
    $openManualFull->update(['stripe_checkout_session_id' => 'cs_open_manual']);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient($expireResponses('cs_open_manual')));
    app(MarkInstallmentPaid::class)($openManualFull->fresh(), SettledVia::Stripe, '2026-08-02', 'MAN-FULL', actor: $admin);

    // 4. Open Checkout session + manual full Stripe booking where staff typed a pi_ string.
    $openStaffPi->update(['stripe_checkout_session_id' => 'cs_open_staff_pi']);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient($expireResponses('cs_open_staff_pi')));
    app(MarkInstallmentPaid::class)($openStaffPi->fresh(), SettledVia::Stripe, '2026-08-02', 'pi_typed_by_staff', actor: $admin);

    $migration = require database_path('migrations/2026_12_28_110000_backfill_legacy_stripe_checkout_settlements.php');
    $migration->up();
    // Idempotent on second run.
    $migration->up();

    expect(StripeCheckoutSettlement::query()->where('payment_installment_id', $legacy->id)->count())->toBe(1)
        ->and($legacy->fresh()->isStripeCheckoutSettled())->toBeTrue()
        ->and(UndoInstallmentPayment::allowed($legacy->fresh()))->toBeFalse()
        ->and($openPartial->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($openPartial->fresh()))->toBeTrue()
        ->and($openManualFull->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($openManualFull->fresh()))->toBeTrue()
        ->and($openStaffPi->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($openStaffPi->fresh()))->toBeTrue();

    // Credit note on open-checkout manual booking does not call Stripe API or fail with creditNoteNoStripePayment.
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);
    $note = app(IssueCreditNote::class)($invManual->fresh(), 5_000, 'Nachlass');
    expect($note->stripe_refund_id)->toBeNull()->and($fake->requests)->toBeEmpty();

    // A late Stripe Checkout payment arriving on cs_open_partial is recorded as an unapplied conflict (never dropped).
    app(MarkInstallmentPaid::class)(
        $openPartial->fresh(),
        SettledVia::Stripe,
        '2026-08-03',
        'pi_later_real',
        amount: $openPartial->fresh()->remaining(),
        checkoutSessionId: 'cs_open_partial',
    );
    $conflict = StripeCheckoutSettlement::query()->where('session_id', 'cs_open_partial')->sole();
    expect($conflict->applied)->toBeFalse()
        ->and($conflict->payment_intent_id)->toBe('pi_later_real')
        ->and($openPartial->fresh()->payment_reference)->toBe('MAN-PART');
});

it('does not backfill a manual Stripe booking recorded via machine ApiToken with a pi_ reference while Checkout is open', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 'cs_open_machine_token', 'object' => 'checkout.session', 'status' => 'open', 'payment_status' => 'unpaid']],
        ['status' => 200, 'body' => ['id' => 'cs_open_machine_token', 'object' => 'checkout.session', 'status' => 'expired', 'payment_status' => 'unpaid']],
    ]));

    $project = bookedContactProject();
    auric444cQuote($project, 100_000, 1900);
    $plan = app(CreatePaymentPlan::class)($project, 60_000, ['2026-09-01']);
    $rate = $plan->installments()->sole();
    $rate->update(['stripe_checkout_session_id' => 'cs_open_machine_token']);

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'machine-pi-ref-1')
        ->postJson("/api/payment-installments/{$rate->public_id}/paid", [
            'paid_on' => '2026-08-10',
            'method' => 'stripe',
            'reference' => 'pi_manual_via_machine_token',
        ])
        ->assertOk();
    useSurface(Surface::ADMIN);

    $migration = require database_path('migrations/2026_12_28_110000_backfill_legacy_stripe_checkout_settlements.php');
    $migration->up();

    expect(StripeCheckoutSettlement::query()->where('payment_installment_id', $rate->id)->exists())->toBeFalse()
        ->and($rate->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($rate->fresh()))->toBeTrue();
});

it('exposes undoable in studio plan data and lets studio undo and redate an uninvoiced manual Stripe payment recorded via API or MCP', function (string $channel) {
    $installment = invoiceablePlan();
    $plan = $installment->plan;
    $admin = staffMember(StaffRole::Admin);

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    if ($channel === 'api') {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-800-uninvoiced-api')
            ->postJson("/api/payment-installments/{$installment->public_id}/paid", [
                'paid_on' => '2026-08-10',
                'method' => 'stripe',
                'reference' => 'API-UNINV',
            ])
            ->assertOk();
    } else {
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
        CrmServer::tool($tool, [
            'installment' => $installment->public_id,
            'paid_on' => '2026-08-10',
            'method' => 'stripe',
            'reference' => 'MCP-UNINV',
        ])->assertOk();
    }

    useSurface(Surface::ADMIN);

    $studioRate = collect(PaymentPlanData::fromModel($plan->fresh('installments'))->installments)
        ->firstWhere('id', $installment->public_id);

    expect($studioRate->invoiceId)->toBeNull()
        ->and($studioRate->settledVia)->toBe('stripe')
        ->and($studioRate->undoable)->toBeTrue();

    $this->actingAs($admin, 'staff')
        ->delete("/raten/{$installment->public_id}/bezahlt")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Scheduled)
        ->and($installment->fresh()->settled_via)->toBeNull();

    $this->actingAs($admin, 'staff')
        ->post("/raten/{$installment->public_id}/bezahlt", [
            'paid_on' => '2026-08-15',
            'method' => 'stripe',
            'reference' => 'CORR-1',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($installment->fresh()->paid_on?->toDateString())->toBe('2026-08-15');
})->with(['api', 'mcp']);
