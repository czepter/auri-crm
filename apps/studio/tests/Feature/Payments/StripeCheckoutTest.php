<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Notifications\Models\InAppNotification;
use App\Payments\Actions\ConfirmInstallmentCheckoutSession;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\Studio\StripePaymentConflict;
use App\Staff\Support\StudioEvents;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    // StudioSettings::current() caches the settings row (T-01).
    Cache::store('redis')->flush();
    // ->first()->update(), not the query builder's mass update: the latter
    // bypasses the model's `encrypted` cast and writes the key columns as
    // plaintext, which then fails to decrypt the moment anything reads them.
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
        // T-08's "see payment status" switch defaults to off and now also
        // gates the checkout route this suite exercises (routes/portal.php).
        'portal_payment_status_enabled' => true,
    ]);
});

// Global state on \Stripe\ApiRequestor — never leaks into a suite that never
// asked for it.
afterEach(fn () => ApiRequestor::setHttpClient(null));

/** @return array{status: int, body: array} */
function m04CheckoutSessionResponse(string $id = 'cs_test_123', string $status = 'open', string $paymentStatus = 'unpaid', int $amountTotal = 45000): array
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
            'payment_intent' => 'pi_test_456',
        ],
    ];
}

/**
 * AURIC-94: the portal takes money for a rate on an issued invoice only.
 *
 * @return array{0: ClientCase, 1: Contact, 2: PaymentPlan, 3: PaymentInstallment}
 */
function m04InvoicedPlan(int $amount = 45000): array
{
    Storage::fake('documents');
    Bus::fake();
    StudioSettings::query()->first()->update(['tax_number' => '22/123/45678']);
    [$project, $contact, $plan, $installment] = m04PlanWithInstallment($amount);
    app(IssueInvoice::class)($installment);

    return [$project, $contact, $plan, $installment->fresh()];
}

/** @return array{0: ClientCase, 1: Contact, 2: PaymentPlan, 3: PaymentInstallment} */
function m04PlanWithInstallment(int $amount = 45000): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => $amount, 'reference' => 'RE-2026-77']);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => $amount]);

    return [$project, $contact, $plan, $installment];
}

// --- App\Payments\Actions\CreateInstallmentCheckoutSession ------------------

it('creates exactly one Checkout Session, in minor units, keyed on the installment\'s public_id and the payable', function () {
    [, , , $installment] = m04PlanWithInstallment(45000);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse()]);
    ApiRequestor::setHttpClient($fake);

    $url = app(CreateInstallmentCheckoutSession::class)($installment, 'https://portal.test/success', 'https://portal.test/cancel');

    expect($url)->toBe('https://checkout.stripe.com/c/pay/cs_test_123')
        ->and($installment->fresh()->stripe_checkout_session_id)->toBe('cs_test_123')
        ->and($fake->requests)->toHaveCount(1);

    $sent = $fake->requests[0];
    expect($sent['params']['line_items'][0]['price_data']['unit_amount'])->toBe(45000)
        ->and($sent['params']['line_items'][0]['price_data']['currency'])->toBe('eur')
        ->and($sent['params']['mode'])->toBe('payment')
        ->and($sent['params']['success_url'])->toBe('https://portal.test/success')
        ->and($sent['params']['cancel_url'])->toBe('https://portal.test/cancel')
        ->and($sent['headers'])->toContain('Idempotency-Key: '.$installment->public_id.':45000');
});

it('reuses the stored session on a repeat call while it is still open, rather than creating a second one', function () {
    [, , , $installment] = m04PlanWithInstallment();

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(),
        m04CheckoutSessionResponse(), // the retrieve the second call makes
    ]);
    ApiRequestor::setHttpClient($fake);

    $create = app(CreateInstallmentCheckoutSession::class);
    $first = $create($installment, 'https://portal.test/success', 'https://portal.test/cancel');
    $second = $create($installment->fresh(), 'https://portal.test/success', 'https://portal.test/cancel');

    expect($first)->toBe($second)
        ->and($fake->requests)->toHaveCount(2)
        ->and($fake->requests[0]['method'])->toBe('post')
        ->and($fake->requests[1]['method'])->toBe('get');
});

it('refuses Stripe Checkout once a manual partial payment exists on the rate (AURIC-810)', function () {
    [, , , $installment] = m04PlanWithInstallment(45000);
    $installment->update(['paid_amount' => 15000, 'status' => PaymentInstallmentStatus::Partial]);

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    expect(fn () => app(CreateInstallmentCheckoutSession::class)($installment, 'https://portal.test/success', 'https://portal.test/cancel'))
        ->toThrow(ValidationException::class);

    expect($fake->requests)->toBeEmpty();
});

it('refuses creating a fresh Stripe session once a part payment was booked after the first session (AURIC-810)', function () {
    [, , , $installment] = m04PlanWithInstallment(45000);

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_test_first'),
    ]);
    ApiRequestor::setHttpClient($fake);

    $create = app(CreateInstallmentCheckoutSession::class);
    $create($installment, 'https://portal.test/success', 'https://portal.test/cancel');

    $installment->fresh()->update(['paid_amount' => 15000, 'status' => PaymentInstallmentStatus::Partial]);

    expect(fn () => $create($installment->fresh(), 'https://portal.test/success', 'https://portal.test/cancel'))
        ->toThrow(ValidationException::class);
});

it('creates a fresh session when the stored one is no longer open', function () {
    [, , , $installment] = m04PlanWithInstallment();

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_test_first'),
        m04CheckoutSessionResponse(id: 'cs_test_first', status: 'expired'),
        m04CheckoutSessionResponse(id: 'cs_test_second'),
    ]);
    ApiRequestor::setHttpClient($fake);

    $create = app(CreateInstallmentCheckoutSession::class);
    $create($installment, 'https://portal.test/success', 'https://portal.test/cancel');
    $second = $create($installment->fresh(), 'https://portal.test/success', 'https://portal.test/cancel');

    expect($second)->toBe('https://checkout.stripe.com/c/pay/cs_test_second')
        ->and($installment->fresh()->stripe_checkout_session_id)->toBe('cs_test_second');
});

// --- App\Payments\Actions\ConfirmInstallmentCheckoutSession -----------------

it('marks the installment paid via Stripe once the returning Checkout Session reports paid', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , $installment] = m04PlanWithInstallment();
    $installment->update(['stripe_checkout_session_id' => 'cs_test_123']);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse(paymentStatus: 'paid')]);
    ApiRequestor::setHttpClient($fake);

    $result = app(ConfirmInstallmentCheckoutSession::class)($installment, 'cs_test_123');

    expect($result->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($result->settled_via)->toBe(SettledVia::Stripe)
        ->and($result->payment_reference)->toBe('pi_test_456');

    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

it('leaves the installment untouched when the session has not been paid yet', function () {
    [, , , $installment] = m04PlanWithInstallment();
    $installment->update(['stripe_checkout_session_id' => 'cs_test_123']);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse(paymentStatus: 'unpaid')]);
    ApiRequestor::setHttpClient($fake);

    $result = app(ConfirmInstallmentCheckoutSession::class)($installment, 'cs_test_123');

    expect($result->status)->toBe(PaymentInstallmentStatus::Scheduled);
});

it('ignores a session id that does not match the installment\'s own stored session, without calling Stripe', function () {
    [, , , $installment] = m04PlanWithInstallment();
    $installment->update(['stripe_checkout_session_id' => 'cs_test_real']);

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    $result = app(ConfirmInstallmentCheckoutSession::class)($installment, 'cs_test_forged');

    expect($result->status)->toBe(PaymentInstallmentStatus::Scheduled)
        ->and($fake->requests)->toBeEmpty();
});

it('is idempotent: confirming an already-paid installment calls Stripe nothing new and dispatches nothing', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , $installment] = m04PlanWithInstallment();
    $installment->update([
        'stripe_checkout_session_id' => 'cs_test_123',
        'status' => PaymentInstallmentStatus::Paid,
        'settled_via' => SettledVia::Stripe,
        'paid_on' => '2026-08-01',
    ]);
    StripeCheckoutSettlement::create([
        'session_id' => 'cs_test_123',
        'payment_installment_id' => $installment->id,
        'payment_intent_id' => 'pi_test_123',
        'amount' => $installment->amount,
        'applied' => true,
    ]);

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    app(ConfirmInstallmentCheckoutSession::class)($installment, 'cs_test_123');

    expect($fake->requests)->toBeEmpty();
    Event::assertNotDispatched(InstallmentPaid::class);
});

it('persists the Stripe PaymentIntent, notifies the studio, and keeps manual undo and credit notes working when a real Stripe payment arrives on a manually paid rate', function (string $via) {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [, , , $installment] = m04InvoicedPlan(45_000);
    $invoice = $installment->invoice;
    $installment->update(['stripe_checkout_session_id' => 'cs_conflict_500']);

    // Staff manually marks the rate paid via transfer while Checkout is still open (expiring the open session).
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_conflict_500', status: 'open', paymentStatus: 'unpaid', amountTotal: 45_000),
        m04CheckoutSessionResponse(id: 'cs_conflict_500', status: 'expired', paymentStatus: 'unpaid', amountTotal: 45_000),
    ]));
    app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2026-08-19', 'UEB-1', actor: $admin);

    if ($via === 'return') {
        $fake = new FakeStripeHttpClient([
            m04CheckoutSessionResponse(id: 'cs_conflict_500', paymentStatus: 'paid', amountTotal: 45_000),
        ]);
        ApiRequestor::setHttpClient($fake);

        app(ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_conflict_500');
        // Second return redirect is idempotent and does not call Stripe or notify again.
        app(ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_conflict_500');
        expect($fake->requests)->toHaveCount(1);
        $expectedIntent = 'pi_test_456';
    } else {
        $webhook = new ProcessStripeWebhookEvent([
            'id' => 'evt_conflict_500',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_conflict_500',
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_real_500',
                    'amount_total' => 45_000,
                ],
            ],
        ]);
        app()->call([$webhook, 'handle']);
        // Replay does not duplicate notifications or audit logs.
        app()->call([$webhook, 'handle']);
        $expectedIntent = 'pi_real_500';
    }

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_conflict_500')->sole();
    expect($settlement->payment_intent_id)->toBe($expectedIntent)
        ->and($settlement->amount)->toBe(45_000)
        ->and($settlement->applied)->toBeFalse();

    $audit = AuditLog::query()->where('event', 'payment_installment.stripe_overpaid')->where('subject', $installment->public_id)->sole();
    expect($audit->context['payment_intent'])->toBe($expectedIntent)
        ->and($audit->context['session_id'])->toBe('cs_conflict_500')
        ->and($audit->context['amount'])->toBe(45_000);

    $notifications = InAppNotification::query()
        ->where('type', StripePaymentConflict::class)
        ->where('notifiable_id', $admin->id)
        ->get();
    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]->data['body'])->toContain($expectedIntent);

    // Manual transfer remains undoable AND creditable without hitting Stripe refunds API.
    expect($installment->fresh()->isStripeCheckoutSettled())->toBeFalse()
        ->and(UndoInstallmentPayment::allowed($installment->fresh()))->toBeTrue();

    $refundClient = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($refundClient);
    $note = app(IssueCreditNote::class)($invoice->fresh(), 10_000, 'Korrektur');
    expect($note->stripe_refund_id)->toBeNull()
        ->and($refundClient->requests)->toBeEmpty();
})->with(['return', 'webhook']);

it('records a conflict without overwriting a partial manual payment or plan openTotal when Stripe pays more than remaining, and surfaces it in StudioEvents and invoice timeline', function () {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [$project, , $plan, $first] = m04InvoicedPlan(50_000);
    $plan->update(['total' => 100_000]);
    PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 50_000, 'sort_order' => 1]);
    $invoice = $first->invoice;

    $first->update(['stripe_checkout_session_id' => 'cs_partial_overpay']);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_partial_overpay', status: 'open', paymentStatus: 'unpaid', amountTotal: 50_000),
        m04CheckoutSessionResponse(id: 'cs_partial_overpay', status: 'expired', paymentStatus: 'unpaid', amountTotal: 50_000),
    ]));
    app(MarkInstallmentPaid::class)($first->fresh(), SettledVia::Transfer, '2026-08-19', 'UEB-2026-99', actor: $admin, amount: 20_000);

    $webhook = new ProcessStripeWebhookEvent([
        'id' => 'evt_partial_overpay',
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'id' => 'cs_partial_overpay',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_overpay_partial',
                'amount_total' => 50_000,
            ],
        ],
    ]);
    app()->call([$webhook, 'handle']);

    $fresh = $first->fresh();
    expect($fresh->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $fresh->paid_amount)->toBe(20_000)
        ->and($fresh->settled_via)->toBe(SettledVia::Transfer)
        ->and($fresh->payment_reference)->toBe('UEB-2026-99')
        ->and(PaymentPlanData::fromModel($plan->fresh('installments'))->openTotal)->toBe(80_000)
        ->and(UndoInstallmentPayment::allowed($fresh))->toBeTrue();

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_partial_overpay')->sole();
    expect($settlement->payment_intent_id)->toBe('pi_overpay_partial')
        ->and($settlement->amount)->toBe(50_000)
        ->and($settlement->applied)->toBeFalse();

    $notification = InAppNotification::query()
        ->where('type', StripePaymentConflict::class)
        ->where('notifiable_id', $admin->id)
        ->sole();
    expect($notification->data['body'])->toContain('pi_overpay_partial');

    // N4: registered in StudioEvents::ALL and visible in the invoice's own timeline.
    expect(StudioEvents::ALL['stripePaymentConflict'] ?? null)->toBe(StripePaymentConflict::class);

    $conflictEntry = collect(InvoiceDetailData::fromModel($invoice->fresh())->timeline)
        ->firstWhere('kind', 'stripeConflict');
    expect($conflictEntry)->not->toBeNull()
        ->and($conflictEntry->detail)->toBe('pi_overpay_partial')
        ->and($conflictEntry->amount)->toBe(50_000);
});

it('tracks earlier Checkout Sessions so a payment on an overwritten session still records its reference and notifies the studio', function (string $via) {
    Event::fake([InstallmentPaid::class]);
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, , $installment] = m04InvoicedPlan(50_000);

    // 1. Open cs_first_500 for 500 EUR (e.g. SEPA in-flight), then open cs_second_500.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_first_500', status: 'open', paymentStatus: 'unpaid', amountTotal: 50_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($installment->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_first_500', status: 'expired', paymentStatus: 'unpaid', amountTotal: 50_000),
        m04CheckoutSessionResponse(id: 'cs_second_500', status: 'open', paymentStatus: 'unpaid', amountTotal: 50_000),
    ]));
    app(CreateInstallmentCheckoutSession::class)($installment->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    expect($installment->fresh()->stripe_checkout_session_id)->toBe('cs_second_500');

    // 2. Manual 200 EUR partial payment expires the open sessions cleanly.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_first_500', status: 'expired', paymentStatus: 'unpaid', amountTotal: 50_000),
        m04CheckoutSessionResponse(id: 'cs_second_500', status: 'open', paymentStatus: 'unpaid', amountTotal: 50_000),
        m04CheckoutSessionResponse(id: 'cs_second_500', status: 'expired', paymentStatus: 'unpaid', amountTotal: 50_000),
    ]));
    app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2026-08-19', 'UEB-N3', actor: $admin, amount: 20_000);

    // 3. Late payment completes on the earlier cs_first_500 -> tracked and recorded as unapplied conflict.
    if ($via === 'webhook') {
        $webhook = new ProcessStripeWebhookEvent([
            'id' => 'evt_earlier_session',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_first_500',
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_from_first_500',
                    'amount_total' => 50_000,
                ],
            ],
        ]);
        app()->call([$webhook, 'handle']);
        $expectedIntent = 'pi_from_first_500';
    } else {
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([
            m04CheckoutSessionResponse(id: 'cs_first_500', status: 'complete', paymentStatus: 'paid', amountTotal: 50_000),
        ]));
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_first_500")
            ->assertOk();
        $expectedIntent = 'pi_test_456';
    }

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_first_500')->sole();
    expect($settlement->payment_intent_id)->toBe($expectedIntent)
        ->and($settlement->amount)->toBe(50_000)
        ->and($settlement->applied)->toBeFalse()
        ->and((int) $installment->fresh()->paid_amount)->toBe(20_000)
        ->and($installment->fresh()->payment_reference)->toBe('UEB-N3');

    $notification = InAppNotification::query()
        ->where('type', StripePaymentConflict::class)
        ->where('notifiable_id', $admin->id)
        ->sole();
    expect($notification->data['body'])->toContain($expectedIntent);
})->with(['webhook', 'return']);

it('books a full Checkout Session exactly once across webhook and return URL and rejects mismatched partial amount as conflict', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , $installment] = m04InvoicedPlan(45_000);
    $installment->update(['stripe_checkout_session_id' => 'cs_test_300']);

    // Partial 300 EUR on 450 EUR invoice must be recorded as unapplied conflict (AURIC-810), never booked.
    $webhook = new ProcessStripeWebhookEvent([
        'id' => 'evt_test_partial_300',
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'id' => 'cs_test_300',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_test_300',
                'amount_total' => 30_000,
            ],
        ],
    ]);
    app()->call([$webhook, 'handle']);

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_test_300', paymentStatus: 'paid', amountTotal: 30_000),
    ]);
    ApiRequestor::setHttpClient($fake);

    app(ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_test_300');

    $fresh = $installment->fresh();
    expect($fresh->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $fresh->paid_amount)->toBe(0)
        ->and(StripeCheckoutSettlement::query()->where('session_id', 'cs_test_300')->sole()->applied)->toBeFalse();
    Event::assertNotDispatched(InstallmentPaid::class);
});

it('records a mismatched partial Checkout Session once when return URL runs before webhook (AURIC-810)', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , $installment] = m04InvoicedPlan(45_000);
    $installment->update(['stripe_checkout_session_id' => 'cs_test_300_b']);

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_test_300_b', paymentStatus: 'paid', amountTotal: 30_000),
    ]);
    ApiRequestor::setHttpClient($fake);

    app(ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_test_300_b');
    app(ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_test_300_b');

    $webhook = new ProcessStripeWebhookEvent([
        'id' => 'evt_test_partial_300_b',
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'id' => 'cs_test_300_b',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_test_300_b',
                'amount_total' => 30_000,
            ],
        ],
    ]);
    app()->call([$webhook, 'handle']);

    $fresh = $installment->fresh();
    expect($fresh->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $fresh->paid_amount)->toBe(0)
        ->and(StripeCheckoutSettlement::query()->where('session_id', 'cs_test_300_b')->count())->toBe(1)
        ->and(StripeCheckoutSettlement::query()->where('session_id', 'cs_test_300_b')->sole()->applied)->toBeFalse();
    Event::assertNotDispatched(InstallmentPaid::class);
});

// --- The portal HTTP boundary -----------------------------------------------

it('starts a Checkout Session from the client\'s own click and redirects to Stripe\'s hosted page', function () {
    [$project, $contact, , $installment] = m04InvoicedPlan(45000);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse()]);
    ApiRequestor::setHttpClient($fake);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$installment->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');

    expect($installment->fresh()->stripe_checkout_session_id)->toBe('cs_test_123');
});

it('404s the checkout click when Stripe is disabled', function () {
    StudioSettings::query()->update(['payments_stripe_enabled' => false]);
    [$project, $contact, , $installment] = m04PlanWithInstallment();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$installment->public_id}/jetzt-zahlen")
        ->assertNotFound();
});

// #418: ein abgewickelter Plan nimmt keine Zahlung mehr an.
it('404s the checkout click on a settled plan', function () {
    [$project, $contact, $plan, $installment] = m04PlanWithInstallment();

    $plan->forceFill(['settled_at' => now()])->save();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$installment->public_id}/jetzt-zahlen")
        ->assertNotFound();
});

it('404s the checkout click for a project the contact is not on', function () {
    [$project, , , $installment] = m04PlanWithInstallment();
    $stranger = Contact::factory()->create();

    $this->actingAs($stranger, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$installment->public_id}/jetzt-zahlen")
        ->assertNotFound();
});

it('404s the checkout click for an installment already paid', function () {
    [$project, $contact, , $installment] = m04PlanWithInstallment();
    $installment->update(['status' => PaymentInstallmentStatus::Paid]);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$installment->public_id}/jetzt-zahlen")
        ->assertNotFound();
});

it('confirms a successful payment synchronously when the client is redirected back, and unlocks exactly what a transfer would', function () {
    Event::fake([InstallmentPaid::class]);
    [$project, $contact, , $installment] = m04PlanWithInstallment();
    $installment->update(['stripe_checkout_session_id' => 'cs_test_123']);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse(paymentStatus: 'paid')]);
    ApiRequestor::setHttpClient($fake);

    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_test_123")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['plan']['installments'][0]['status'])->toBe('paid');
    Event::assertDispatchedTimes(InstallmentPaid::class, 1);
});

it('never puts the Stripe secret key anywhere in the checkout redirect response', function () {
    [$project, $contact, , $installment] = m04PlanWithInstallment();

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse()]);
    ApiRequestor::setHttpClient($fake);

    $response = $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$installment->public_id}/jetzt-zahlen");

    expect($response->getContent())->not->toContain('sk_test_abc123');
});

it('records a late Stripe checkout session as an unapplied conflict when a concurrent manual partial payment arrived between load and lock (AURIC-810)', function () {
    Exceptions::fake();
    [, , , $installment] = m04PlanWithInstallment(45_000);
    // Load the installment before a concurrent manual partial payment arrives.
    $stale = $installment->fresh();

    app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2026-08-19', 'PARTIAL', amount: 15_000);

    // Stripe paid 300 EUR for session cs_concurrent_1 — recorded as unapplied conflict (never mixed or silently dropped).
    app(MarkInstallmentPaid::class)(
        $stale,
        SettledVia::Stripe,
        '2026-08-20',
        'pi_concurrent_1',
        amount: 30_000,
        checkoutSessionId: 'cs_concurrent_1',
    );

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $installment->fresh()->paid_amount)->toBe(15_000)
        ->and(StripeCheckoutSettlement::query()->where('session_id', 'cs_concurrent_1')->sole()->applied)->toBeFalse();

    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'cs_concurrent_1'));
});

it('scopes stripe_checkout_settlements deduplication per tenant', function () {
    [, , , $installment] = m04PlanWithInstallment(45_000);
    $installment->update(['stripe_checkout_session_id' => 'cs_shared_session']);

    // Another tenant already settled the same session_id string.
    DB::table('stripe_checkout_settlements')->insert([
        'tenant_id' => '00000000-0000-4000-8000-000000000099',
        'session_id' => 'cs_shared_session',
        'payment_installment_id' => $installment->id,
        'created_at' => now(),
    ]);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse(id: 'cs_shared_session', paymentStatus: 'paid', amountTotal: 45_000)]);
    ApiRequestor::setHttpClient($fake);

    app(ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_shared_session');

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $installment->fresh()->paid_amount)->toBe(45_000);
});
