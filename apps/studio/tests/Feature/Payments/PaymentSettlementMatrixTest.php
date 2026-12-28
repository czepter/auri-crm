<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Notifications\Jobs\SendMailNotification;
use App\Notifications\Models\InAppNotification;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\OverdueReason;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentOverdue;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\Studio\StripePaymentConflict;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Staff\Support\StudioEvents;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Storage::fake('documents');
    Bus::fake();
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'tax_number' => '22/123/45678',
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
        'portal_payment_status_enabled' => true,
    ]);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/**
 * @param  list<int>  $amounts
 * @return array{0: ClientCase, 1: Contact, 2: PaymentPlan, 3: list<PaymentInstallment>, 4: list<Invoice>}
 */
function matrixBSetup(array $amounts = [50_000]): array
{
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()]);

    $dates = array_map(fn (int $i) => sprintf('2026-09-%02d', $i + 1), array_keys($amounts));
    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), $dates);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $invoices = [];

    foreach ($amounts as $index => $amount) {
        $rates[$index]->update(['amount' => $amount]);
        $invoices[] = app(IssueInvoice::class)($rates[$index]->fresh());
    }

    return [
        $project->fresh(),
        $contact->fresh(),
        $plan->fresh(),
        $rates->map(fn (PaymentInstallment $row) => $row->fresh())->all(),
        $invoices,
    ];
}

/** @return array{status: int, body: array<string, mixed>} */
function matrixBSession(string $id, string $status = 'open', string $paymentStatus = 'unpaid', int $amountTotal = 50_000, string $intent = 'pi_matrix_1'): array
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

function matrixBWebhook(string $type, string $sessionId, int $amountTotal = 50_000, string $intent = 'pi_matrix_wh', string $paymentStatus = 'paid'): void
{
    $job = new ProcessStripeWebhookEvent([
        'id' => 'evt_'.uniqid(),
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

// B1: Manuelle Vollzahlung (Überweisung)
it('B1: records full manual transfer payment, lowers openTotal, fires InstallmentPaid once, and remains undoable', function () {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1, $r2]] = matrixBSetup([50_000, 50_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-B1', actor: $admin);

    $r1 = $r1->fresh();
    $planData = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.creditNotes', 'installments.stripeCheckoutSettlements']));

    expect($r1->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->paid_amount)->toBe(50_000)
        ->and($r1->settled_via)->toBe(SettledVia::Transfer)
        ->and($r1->payment_reference)->toBe('UEB-B1')
        ->and($planData->openTotal)->toBe(50_000)
        ->and($planData->installments[0]->undoable)->toBeTrue();
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

// B2: Manuelle Teilzahlung -> Restzahlung -> Überzahlung abgewiesen
it('B2: accumulates manual partial payments, fires InstallmentPaid only on completion, and rejects manual overpayment', function () {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-P1', actor: $admin, amount: 20_000);
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and($r1->fresh()->remaining())->toBe(30_000)
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(30_000);
    Event::assertNotDispatched(InstallmentPaid::class);

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-TOO-MUCH', actor: $admin, amount: 35_000))
        ->toThrow(ValidationException::class);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-P2', actor: $admin, amount: 30_000);
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000);
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-22', 'UEB-EXTRA', actor: $admin, amount: 1_000))
        ->toThrow(ValidationException::class);
});

// B3: Manuelle Stripe-Buchung (UI/API/MCP, auch mit pi_-Referenz) bleibt korrigierbar & triggert keinen Stripe-Refund
it('B3: keeps manual Stripe booking undoable and avoids automatic Stripe refund on credit note', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1], [$inv1]] = matrixBSetup([50_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Stripe, '2026-08-20', 'pi_manual_b3', actor: $admin);

    expect($r1->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeTrue()
        ->and(InvoiceDetailData::fromModel($inv1->fresh())->undoablePaymentId)->toBe($r1->public_id);

    // Undo and re-record cleanly.
    app(UndoInstallmentPayment::class)($r1->fresh(), $admin);
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $r1->fresh()->paid_amount)->toBe(0);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-21', 'pi_manual_b3_fixed', actor: $admin);
    // Credit note must NOT hit Stripe API (no FakeStripeHttpClient configured -> real call would fail).
    $note = app(IssueCreditNote::class)($inv1->fresh(), 20_000, 'Korrektur', actor: $admin);
    expect($note->stripe_refund_id)->toBeNull();
});

// B4: Legacy-Migration 2026_12_28_110000 unterscheidet echte Checkout-Buchung (ohne api_token.call) von manueller API/MCP-Stripe-Buchung
it('B4: backfills only provably genuine Stripe Checkout rows and leaves API/MCP manual Stripe bookings undoable', function () {
    [, , , [$rCheckout, $rApi]] = matrixBSetup([50_000, 50_000]);

    $tCheckout = now()->subDays(2);
    $tApi = now()->subDay();
    $rCheckout->update([
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_amount' => 50_000,
        'paid_on' => $tCheckout->toDateString(),
        'payment_reference' => 'pi_legacy_real',
        'stripe_checkout_session_id' => 'cs_legacy_real',
    ]);
    AuditLog::create([
        'tenant_id' => $rCheckout->tenant_id,
        'event' => 'payment_installment.paid',
        'actor_id' => null,
        'subject' => $rCheckout->public_id,
        'context' => ['method' => 'stripe', 'reference' => 'pi_legacy_real'],
        'created_at' => $tCheckout,
    ]);

    $rApi->update([
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_amount' => 50_000,
        'paid_on' => $tApi->toDateString(),
        'payment_reference' => 'pi_legacy_mcp',
        'stripe_checkout_session_id' => 'cs_legacy_abandoned',
    ]);
    AuditLog::create([
        'tenant_id' => $rApi->tenant_id,
        'event' => 'payment_installment.paid',
        'actor_id' => null,
        'subject' => $rApi->public_id,
        'context' => ['method' => 'stripe', 'reference' => 'pi_legacy_mcp'],
        'created_at' => $tApi,
    ]);
    AuditLog::create([
        'tenant_id' => $rApi->tenant_id,
        'event' => 'api_token.call',
        'actor_id' => null,
        'subject' => 'token-1',
        'context' => ['method' => 'POST', 'path' => "api/v1/raten/{$rApi->public_id}/bezahlt"],
        'created_at' => $tApi,
    ]);

    $migration = require database_path('migrations/2026_12_28_110000_backfill_legacy_stripe_checkout_settlements.php');
    $migration->up();

    expect($rCheckout->fresh()->isStripeCheckoutSettled())->toBeTrue()
        ->and(UndoInstallmentPayment::allowed($rCheckout->fresh()))->toBeFalse()
        ->and($rApi->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($rApi->fresh()))->toBeTrue();
});

// B5: Stripe Checkout aktuelle Session — Webhook vor Return-URL & Return-URL vor Webhook
it('B5: books current Checkout Session exactly once regardless of webhook/return order and locks undo', function (string $first) {
    Event::fake([InstallmentPaid::class]);
    [$project, $contact, , [$r1], [$inv1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b5')]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    if ($first === 'webhook') {
        matrixBWebhook('checkout.session.completed', 'cs_b5', 50_000, 'pi_b5');
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b5', 'complete', 'paid', 50_000, 'pi_b5')]));
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_b5")
            ->assertOk();
    } else {
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b5', 'complete', 'paid', 50_000, 'pi_b5')]));
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_b5")
            ->assertOk();
        matrixBWebhook('checkout.session.completed', 'cs_b5', 50_000, 'pi_b5');
    }

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_b5')->sole();
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and($settlement->applied)->toBeTrue()
        ->and($settlement->payment_intent_id)->toBe('pi_b5')
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeFalse()
        ->and(InvoiceDetailData::fromModel($inv1->fresh())->undoablePaymentId)->toBeNull()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->count())->toBe(0);
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
})->with(['webhook', 'return']);

// B6: Doppelte Webhook-Zustellung derselben Session bleibt idempotent
it('B6: ignores duplicate Stripe webhook for the same session idempotently without conflict', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b6')]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    matrixBWebhook('checkout.session.completed', 'cs_b6', 50_000, 'pi_b6');
    matrixBWebhook('checkout.session.completed', 'cs_b6', 50_000, 'pi_b6');

    expect(StripeCheckoutSettlement::query()->where('session_id', 'cs_b6')->count())->toBe(1)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->count())->toBe(0);
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

// B7: Manuell voll bezahlt -> Stripe auf aktueller Session kommt nach -> Konflikt, manuelle Zahlung bleibt undoable
it('B7: records overpaid conflict when Stripe arrives after manual full payment, preserving manual payment and undoability', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1, $r2], [$inv1]] = matrixBSetup([50_000, 50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b7')]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B7', actor: $admin);
    matrixBWebhook('checkout.session.completed', 'cs_b7', 50_000, 'pi_b7_late');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_b7')->sole();
    $planData = PaymentPlanData::fromModel($plan->fresh(['installments.stripeCheckoutSettlements', 'installments.invoice.creditNotes']));

    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_b7_late')
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and($r1->fresh()->settled_via)->toBe(SettledVia::Transfer)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-B7')
        ->and($planData->openTotal)->toBe(50_000)
        ->and($planData->installments[0]->undoable)->toBeTrue()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1)
        ->and(collect(InvoiceDetailData::fromModel($inv1->fresh())->timeline)->firstWhere('kind', 'stripeConflict')?->detail)->toBe('pi_b7_late');
});

// B8: Manuell teilbezahlt (Partial) -> Stripe zahlt alten höheren Betrag (> Rest) -> Konflikt, kein Überschreiben
it('B8: records exceeds_remaining conflict on partial rate when Stripe pays more than remaining without altering manual data or openTotal', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1, $r2], [$inv1]] = matrixBSetup([50_000, 50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b8', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B8', actor: $admin, amount: 20_000);
    matrixBWebhook('checkout.session.completed', 'cs_b8', 50_000, 'pi_b8_over');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_b8')->sole();
    $planData = PaymentPlanData::fromModel($plan->fresh(['installments.stripeCheckoutSettlements', 'installments.invoice.creditNotes']));

    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_b8_over')
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $r1->fresh()->paid_amount)->toBe(20_000)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-B8')
        ->and($planData->openTotal)->toBe(80_000)
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeTrue()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// B9: Manuell teilbezahlt (Partial) -> neue Stripe-Session zahlt exakten Restbetrag -> regulär Paid
it('B9: settles partial rate cleanly when new Stripe session pays exact remaining balance', function () {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-B9', actor: $admin, amount: 20_000);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b9_300', amountTotal: 30_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    matrixBWebhook('checkout.session.completed', 'cs_b9_300', 30_000, 'pi_b9_300');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(0)
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeFalse()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->count())->toBe(0);
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

// B10: Überschriebene frühere Session -> Zahlung über Webhook ODER Portal-Return-URL löst Konflikt mit pi_-Referenz aus
it('B10: resolves earlier overwritten Checkout Session on both webhook and portal return URL', function (string $via) {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, , [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b10_old', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B10', actor: $admin, amount: 20_000);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        matrixBSession('cs_b10_old', 'open', 'unpaid', 50_000),
        matrixBSession('cs_b10_new', 'open', 'unpaid', 30_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    if ($via === 'webhook') {
        matrixBWebhook('checkout.session.completed', 'cs_b10_old', 50_000, 'pi_b10_old');
    } else {
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b10_old', 'complete', 'paid', 50_000, 'pi_b10_old')]));
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_b10_old")
            ->assertOk();
    }

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_b10_old')->sole();
    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_b10_old')
        ->and((int) $r1->fresh()->paid_amount)->toBe(20_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
})->with(['webhook', 'return']);

// B11: Zwei Stripe-Sessions (SEPA in-flight cs_1 + zweite Session cs_2) -> beide bezahlt -> cs_2 bucht, cs_1 Konflikt
it('B11: books newer session and records conflict when earlier SEPA async_payment_succeeded arrives later', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_sepa_1', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // SEPA completed checkout (payment still unpaid), client starts a second card session.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        matrixBSession('cs_sepa_1', 'complete', 'unpaid', 50_000),
        matrixBSession('cs_card_2', 'open', 'unpaid', 50_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    matrixBWebhook('checkout.session.completed', 'cs_card_2', 50_000, 'pi_card_2');
    matrixBWebhook('checkout.session.async_payment_succeeded', 'cs_sepa_1', 50_000, 'pi_sepa_1');

    $applied = StripeCheckoutSettlement::query()->where('session_id', 'cs_card_2')->sole();
    $conflict = StripeCheckoutSettlement::query()->where('session_id', 'cs_sepa_1')->sole();

    expect($applied->applied)->toBeTrue()
        ->and($conflict->applied)->toBeFalse()
        ->and($conflict->payment_intent_id)->toBe('pi_sepa_1')
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and($r1->fresh()->payment_reference)->toBe('pi_card_2')
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(0)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// B12: Stripe-Teilzahlung (300 €) -> Rest via 2. Stripe-Session ODER manuelle Überweisung + Gutschrift nutzt Stripe-PI
it('B12a: completes partial Stripe payment via a second Stripe session for the remaining balance', function () {
    Event::fake([InstallmentPaid::class]);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_p1', amountTotal: 30_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_p1', 30_000, 'pi_p1');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and($r1->fresh()->remaining())->toBe(20_000)
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeFalse();

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        matrixBSession('cs_p1', 'complete', 'paid', 30_000, 'pi_p1'),
        matrixBSession('cs_p2', 'open', 'unpaid', 20_000, 'pi_p2'),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_p2', 20_000, 'pi_p2');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(0);
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

it('B12b: completes partial Stripe payment via manual transfer while keeping Stripe lock and refunding against Stripe PI', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1], [$inv1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_p1', amountTotal: 30_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_p1', 30_000, 'pi_stripe_300');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-REST-200', actor: $admin, amount: 20_000);

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($r1->fresh()->isStripeCheckoutSettled())->toBeTrue()
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeFalse();

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_b12b', 'object' => 'refund', 'amount' => 30_000, 'payment_intent' => 'pi_stripe_300']],
    ]);
    ApiRequestor::setHttpClient($fake);

    $note = app(IssueCreditNote::class)($inv1->fresh(), 30_000, 'Teilerstattung', actor: $admin);
    expect($note->stripe_refund_id)->toBe('re_b12b')
        ->and($fake->requests[0]['params']['payment_intent'])->toBe('pi_stripe_300');
});

// B13: Rate storniert (Korrektur) nach Session-Start -> Stripe-Eingang (Webhook + Return-URL) speichert Referenz, meldet Konflikt & erscheint auf stornierter Rechnung
it('B13: records cancelled conflict with reference and studio notice when Stripe settles an earlier session of a cancelled rate', function (string $via) {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, , [$r1], [$inv1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b13_old', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Betrag geändert', actor: $admin);

    if ($via === 'webhook') {
        matrixBWebhook('checkout.session.completed', 'cs_b13_old', 50_000, 'pi_b13_cancelled');
    } else {
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b13_old', 'complete', 'paid', 50_000, 'pi_b13_cancelled')]));
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_b13_old")
            ->assertOk();
    }

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_b13_old')->sole();
    $timeline = collect(InvoiceDetailData::fromModel($inv1->fresh())->timeline)->firstWhere('kind', 'stripeConflict');

    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_b13_cancelled')
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1)
        ->and($timeline?->detail)->toBe('pi_b13_cancelled')
        ->and($timeline?->amount)->toBe(50_000);
})->with(['webhook', 'return']);

// B14: async_payment_failed auf älterer Session: bei offener Rate PaymentFailed, bei bezahlter/stornierter Rate No-Op
it('B14: handles async_payment_failed on earlier session cleanly across open, paid, and cancelled states', function () {
    Event::fake([InstallmentOverdue::class]);
    $admin = staffMember(StaffRole::Admin);
    [, , , [$rOpen, $rPaid, $rCancelled], [, , $invCancelled]] = matrixBSetup([50_000, 50_000, 50_000]);

    foreach ([[$rOpen, 'cs_fail_open'], [$rPaid, 'cs_fail_paid'], [$rCancelled, 'cs_fail_cancelled']] as [$rate, $cs]) {
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession($cs)]));
        app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    }

    app(MarkInstallmentPaid::class)($rPaid->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B14', actor: $admin);
    app(CancelInvoice::class)($invCancelled->fresh(), CancellationKind::Void, 'Wegfall', actor: $admin);

    matrixBWebhook('checkout.session.async_payment_failed', 'cs_fail_open', 50_000, 'pi_f1', 'unpaid');
    matrixBWebhook('checkout.session.async_payment_failed', 'cs_fail_paid', 50_000, 'pi_f2', 'unpaid');
    matrixBWebhook('checkout.session.async_payment_failed', 'cs_fail_cancelled', 50_000, 'pi_f3', 'unpaid');

    expect($rOpen->fresh()->overdue_reason)->toBe(OverdueReason::PaymentFailed)
        ->and($rPaid->fresh()->overdue_notified_at)->toBeNull()
        ->and($rCancelled->fresh()->overdue_notified_at)->toBeNull();
    Event::assertDispatchedTimes(InstallmentOverdue::class, 1);
});

// B15: Storno bei unbezahlt vs. manuell teilbezahlt -> nach Undo wieder stornierbar
it('B15: refuses cancelling a manually paid or partially paid invoice until the manual payment is undone', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1], [$inv1]] = matrixBSetup([50_000]);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-B15', actor: $admin, amount: 20_000);

    expect(fn () => app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Test', actor: $admin))
        ->toThrow(ValidationException::class, __('payments.cancelPaidRefused'));

    app(UndoInstallmentPayment::class)($r1->fresh(), $admin);
    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Void, 'Wegfall', actor: $admin);

    expect($inv1->fresh()->isCancelled())->toBeTrue()
        ->and($plan->fresh()->total)->toBe(0);
});

// B16: UndoInstallmentPayment gesperrt nach Gutschrift und nach Planabschluss
it('B16: blocks UndoInstallmentPayment after credit note or settled payment plan', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1, $r2], [$inv1]] = matrixBSetup([50_000, 50_000]);
    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-B16-1', actor: $admin);
    app(IssueCreditNote::class)($inv1->fresh(), 10_000, 'Teilgutschrift', actor: $admin);

    expect(UndoInstallmentPayment::allowed($r1->fresh()))->toBeFalse()
        ->and(fn () => app(UndoInstallmentPayment::class)($r1->fresh(), $admin))->toThrow(DomainException::class);

    app(MarkInstallmentPaid::class)($r2, SettledVia::Transfer, '2026-08-20', 'UEB-B16-2', actor: $admin);
    $plan->update(['settled_at' => now()]);

    expect(UndoInstallmentPayment::allowed($r2->fresh()))->toBeFalse()
        ->and(fn () => app(UndoInstallmentPayment::class)($r2->fresh(), $admin))->toThrow(DomainException::class);
});

// B17: Gutschrift-Obergrenze & Teil-/Vollgutschriften
it('B17: enforces paidAmount minus creditedAmount cap on credit notes', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1], [$inv1]] = matrixBSetup([50_000]);

    expect(fn () => app(IssueCreditNote::class)($inv1->fresh(), 10_000, 'Unbezahlt', actor: $admin))
        ->toThrow(ValidationException::class);

    app(MarkInstallmentPaid::class)($r1, SettledVia::Transfer, '2026-08-20', 'UEB-B17', actor: $admin, amount: 30_000);
    app(IssueCreditNote::class)($inv1->fresh(), 20_000, 'Teil 1', actor: $admin);

    expect(fn () => app(IssueCreditNote::class)($inv1->fresh(), 15_000, 'Zu hoch', actor: $admin))
        ->toThrow(ValidationException::class);

    $note2 = app(IssueCreditNote::class)($inv1->fresh(), 10_000, 'Rest', actor: $admin);
    expect($note2->amount)->toBe(10_000)
        ->and($inv1->fresh()->creditedAmount())->toBe(30_000);
});

// B18: StudioEvents::ALL Registrierung + Audit-Log + Timeline-Sichtbarkeit
it('B18: registers StripePaymentConflict in StudioEvents::ALL and records audit log on conflict', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1], [$inv1]] = matrixBSetup([50_000]);

    expect(StudioEvents::ALL['stripePaymentConflict'] ?? null)->toBe(StripePaymentConflict::class);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b18')]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B18', actor: $admin);

    matrixBWebhook('checkout.session.completed', 'cs_b18', 50_000, 'pi_b18');

    $audit = AuditLog::query()->where('event', 'payment_installment.stripe_overpaid')->where('subject', $r1->public_id)->sole();
    expect($audit->context['payment_intent'])->toBe('pi_b18')
        ->and(collect(InvoiceDetailData::fromModel($inv1->fresh())->timeline)->firstWhere('kind', 'stripeConflict')?->detail)->toBe('pi_b18');
});

// B19: Manuelle Teilzahlung -> Rückgängig (Undo) -> ältere Stripe-Session über Vollbetrag bucht regulär ohne Konflikt
it('B19: settles earlier full-amount Stripe session normally after a manual partial payment was undone', function () {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b19_500', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B19', actor: $admin, amount: 20_000);
    app(UndoInstallmentPayment::class)($r1->fresh(), $admin);

    matrixBWebhook('checkout.session.completed', 'cs_b19_500', 50_000, 'pi_b19_500');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_b19_500')->sole();
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and($settlement->applied)->toBeTrue()
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(0)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->count())->toBe(0);
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

// B20: Nach ungebuchtem Stripe-Konflikt (applied = false) bleibt Fehlbuchung per Undo korrigierbar und neue Session buchbar
it('B20: allows undoing a manual payment even after an unapplied Stripe conflict and settling via a new session', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b20_1', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-WRONG', actor: $admin);
    matrixBWebhook('checkout.session.completed', 'cs_b20_1', 50_000, 'pi_b20_conflict');

    expect(UndoInstallmentPayment::allowed($r1->fresh()))->toBeTrue();
    app(UndoInstallmentPayment::class)($r1->fresh(), $admin);
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        matrixBSession('cs_b20_1', 'complete', 'paid', 50_000, 'pi_b20_conflict'),
        matrixBSession('cs_b20_2', 'open', 'unpaid', 50_000, 'pi_b20_2'),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_b20_2', 50_000, 'pi_b20_2');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and(StripeCheckoutSettlement::query()->where('session_id', 'cs_b20_2')->sole()->applied)->toBeTrue()
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeFalse();
});

// B21: Stripe-Teilzahlung (Partial, 300 €) -> ältere Session über 500 € (> 200 € Rest) löst Konflikt aus ohne 300-€-Stripe-Referenz zu überschreiben
it('B21: records exceeds_remaining conflict when an older larger Stripe session arrives after a partial Stripe payment', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b21_old_500', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        matrixBSession('cs_b21_old_500', 'expired', 'unpaid', 50_000),
        matrixBSession('cs_b21_part_300', 'open', 'unpaid', 30_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    matrixBWebhook('checkout.session.completed', 'cs_b21_part_300', 30_000, 'pi_b21_300');
    matrixBWebhook('checkout.session.completed', 'cs_b21_old_500', 50_000, 'pi_b21_500_late');

    $conflict = StripeCheckoutSettlement::query()->where('session_id', 'cs_b21_old_500')->sole();
    expect($conflict->applied)->toBeFalse()
        ->and($conflict->payment_intent_id)->toBe('pi_b21_500_late')
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $r1->fresh()->paid_amount)->toBe(30_000)
        ->and($r1->fresh()->payment_reference)->toBe('pi_b21_300')
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(20_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// B22: Manuelle API/MCP-Stripe-Buchung bei offener Checkout-Session -> späterer echter Stripe-Checkout wird nicht verworfen, sondern als Konflikt erfasst
it('B22: records conflict when real Stripe Checkout arrives after a manual API/MCP Stripe booking on the same rate', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b22_real', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Manual API/MCP booking (actor: null, checkoutSessionId: null)
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-20', 'pi_manual_api_b22');
    expect(UndoInstallmentPayment::allowed($r1->fresh()))->toBeTrue();

    // Later real Checkout payment arrives on cs_b22_real
    matrixBWebhook('checkout.session.completed', 'cs_b22_real', 50_000, 'pi_real_checkout_b22');

    $conflict = StripeCheckoutSettlement::query()->where('session_id', 'cs_b22_real')->sole();
    expect($conflict->applied)->toBeFalse()
        ->and($conflict->payment_intent_id)->toBe('pi_real_checkout_b22')
        ->and($r1->fresh()->payment_reference)->toBe('pi_manual_api_b22')
        ->and(UndoInstallmentPayment::allowed($r1->fresh()))->toBeTrue()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// B23 (R2): Zweiter Checkout-Start innerhalb von 24 h bei identischem Restbetrag sendet einen neuen Idempotency-Key
it('B23: sends a distinct Stripe Idempotency-Key when creating a fresh session for the same remaining amount', function (string $scenario) {
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1]] = matrixBSetup([50_000]);

    $firstFake = new FakeStripeHttpClient([matrixBSession('cs_b23_first', 'open', 'unpaid', 50_000)]);
    ApiRequestor::setHttpClient($firstFake);
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $firstKey = collect($firstFake->requests[0]['headers'])->first(fn (string $h) => str_starts_with($h, 'Idempotency-Key:'));

    if ($scenario === 'undo_after_conflict') {
        Exceptions::fake();
        app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-WRONG', actor: $admin);
        matrixBWebhook('checkout.session.completed', 'cs_b23_first', 50_000, 'pi_b23_conflict');
        app(UndoInstallmentPayment::class)($r1->fresh(), $admin);
        $retrieveStatus = ['complete', 'paid'];
    } elseif ($scenario === 'sepa_inflight') {
        $retrieveStatus = ['complete', 'unpaid'];
    } else {
        $retrieveStatus = ['expired', 'unpaid'];
    }

    $secondFake = new FakeStripeHttpClient([
        matrixBSession('cs_b23_first', $retrieveStatus[0], $retrieveStatus[1], 50_000),
        matrixBSession('cs_b23_second', 'open', 'unpaid', 50_000),
    ]);
    ApiRequestor::setHttpClient($secondFake);
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $secondKey = collect($secondFake->requests[1]['headers'])->first(fn (string $h) => str_starts_with($h, 'Idempotency-Key:'));

    expect($firstKey)->not->toBeNull()
        ->and($secondKey)->not->toBeNull()
        ->and($secondKey)->not->toBe($firstKey);
})->with(['sepa_inflight', 'undo_after_conflict', 'expired']);

// B24a (R3): Gestückelte 2× Stripe-Zahlung (300 € pi_1 + 200 € pi_2) -> Vollgutschrift, Folgegutschriften & SettlePaymentPlan
it('B24a: splits full, sequential, and plan-settlement refunds cleanly across multiple Stripe PaymentIntents', function (string $mode) {
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1], [$inv1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_s1', amountTotal: 30_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_s1', 30_000, 'pi_split_1');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        matrixBSession('cs_s1', 'complete', 'paid', 30_000, 'pi_split_1'),
        matrixBSession('cs_s2', 'open', 'unpaid', 20_000, 'pi_split_2'),
    ]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_s2', 20_000, 'pi_split_2');

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_split_1', 'object' => 'refund', 'amount' => 30_000, 'payment_intent' => 'pi_split_1']],
        ['status' => 200, 'body' => ['id' => 're_split_2', 'object' => 'refund', 'amount' => 20_000, 'payment_intent' => 'pi_split_2']],
    ]);
    ApiRequestor::setHttpClient($fake);

    if ($mode === 'full') {
        $note = app(IssueCreditNote::class)($inv1->fresh(), 50_000, 'Vollgutschrift', actor: $admin);
        expect($note->amount)->toBe(50_000)
            ->and($note->stripe_refund_id)->toBe('re_split_1,re_split_2');
    } elseif ($mode === 'sequential') {
        $note1 = app(IssueCreditNote::class)($inv1->fresh(), 30_000, 'Teil 1', actor: $admin);
        $note2 = app(IssueCreditNote::class)($inv1->fresh(), 20_000, 'Teil 2', actor: $admin);
        expect($note1->stripe_refund_id)->toBe('re_split_1')
            ->and($note2->stripe_refund_id)->toBe('re_split_2');
    } else {
        app(SettlePaymentPlan::class)($plan->fresh(), [$r1->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin);
        expect($inv1->fresh()->creditedAmount())->toBe(50_000);
    }

    expect($fake->requests)->toHaveCount(2)
        ->and($fake->requests[0]['params'])->toMatchArray(['payment_intent' => 'pi_split_1', 'amount' => 30_000])
        ->and($fake->requests[1]['params'])->toMatchArray(['payment_intent' => 'pi_split_2', 'amount' => 20_000]);
})->with(['full', 'sequential', 'settle_plan']);

// B24b (R3): Gestückelte Mischzahlung (300 € Stripe pi_1 + 200 € Überweisung) -> Vollgutschrift, Folgegutschriften & SettlePaymentPlan übersteigen Stripe-Anteil nie
it('B24b: caps Stripe refunds at the Stripe-settled portion on mixed Stripe plus transfer rates across full, sequential, and settle-plan credits', function (string $mode) {
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1], [$inv1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_m1', amountTotal: 30_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    matrixBWebhook('checkout.session.completed', 'cs_m1', 30_000, 'pi_mix_300');

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-MIX-200', actor: $admin, amount: 20_000);

    $fake = new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 're_mix_300', 'object' => 'refund', 'amount' => 30_000, 'payment_intent' => 'pi_mix_300']],
    ]);
    ApiRequestor::setHttpClient($fake);

    if ($mode === 'full') {
        $note = app(IssueCreditNote::class)($inv1->fresh(), 50_000, 'Vollgutschrift', actor: $admin);
        expect($note->amount)->toBe(50_000)
            ->and($note->stripe_refund_id)->toBe('re_mix_300');
    } elseif ($mode === 'sequential') {
        $note1 = app(IssueCreditNote::class)($inv1->fresh(), 30_000, 'Stripe-Anteil', actor: $admin);
        $note2 = app(IssueCreditNote::class)($inv1->fresh(), 20_000, 'Überweisungs-Anteil', actor: $admin);
        expect($note1->stripe_refund_id)->toBe('re_mix_300')
            ->and($note2->stripe_refund_id)->toBeNull();
    } else {
        app(SettlePaymentPlan::class)($plan->fresh(), [$r1->public_id => ['action' => 'credit', 'amount' => 50_000]], $admin);
        expect($inv1->fresh()->creditedAmount())->toBe(50_000);
    }

    expect($fake->requests)->toHaveCount(1)
        ->and($fake->requests[0]['params'])->toMatchArray(['payment_intent' => 'pi_mix_300', 'amount' => 30_000]);
})->with(['full', 'sequential', 'settle_plan']);

// B25: exceeds_remaining versendet E-Mail + In-App mit Restbetrag und SettlePaymentPlan ignoriert unangewandte Konflikte sauber
it('B25: sends mail and in-app notice with remaining amount on exceeds_remaining conflict and keeps SettlePaymentPlan functional', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = matrixBSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([matrixBSession('cs_b25', amountTotal: 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-B25', actor: $admin, amount: 20_000);

    matrixBWebhook('checkout.session.completed', 'cs_b25', 50_000, 'pi_b25_over');

    $notice = InAppNotification::query()
        ->where('type', StripePaymentConflict::class)
        ->where('notifiable_id', $admin->id)
        ->sole();

    expect($notice->data['title'])->toBe('Überzahlung über Stripe prüfen')
        ->and($notice->data['body'])->toContain('pi_b25_over')
        ->and($notice->data['body'])->toContain(DocumentMergeData::money(30_000));

    Bus::assertDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StripePaymentConflict);

    // SettlePaymentPlan keeping the 200 EUR manual partial payment must succeed without trying to refund the unapplied conflict.
    app(SettlePaymentPlan::class)($plan->fresh(), [$r1->public_id => ['action' => 'keep']], $admin);
    expect($plan->fresh()->isSettled())->toBeTrue();
});
