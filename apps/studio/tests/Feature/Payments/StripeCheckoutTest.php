<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Actions\ConfirmInstallmentCheckoutSession;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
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

it('charges the remainder after a part payment, and keys the session on it', function () {
    [, , , $installment] = m04PlanWithInstallment(45000);
    $installment->update(['paid_amount' => 15000, 'status' => PaymentInstallmentStatus::Partial]);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse(amountTotal: 30000)]);
    ApiRequestor::setHttpClient($fake);

    app(CreateInstallmentCheckoutSession::class)($installment, 'https://portal.test/success', 'https://portal.test/cancel');

    $sent = $fake->requests[0];
    expect($sent['params']['line_items'][0]['price_data']['unit_amount'])->toBe(30000)
        ->and($sent['headers'])->toContain('Idempotency-Key: '.$installment->public_id.':30000');
});

it('creates a fresh session when the stored one no longer matches the payable', function () {
    [, , , $installment] = m04PlanWithInstallment(45000);

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_test_first'),
        m04CheckoutSessionResponse(id: 'cs_test_first'),
        m04CheckoutSessionResponse(id: 'cs_test_second', amountTotal: 30000),
    ]);
    ApiRequestor::setHttpClient($fake);

    $create = app(CreateInstallmentCheckoutSession::class);
    $create($installment, 'https://portal.test/success', 'https://portal.test/cancel');

    $installment->fresh()->update(['paid_amount' => 15000, 'status' => PaymentInstallmentStatus::Partial]);
    $second = $create($installment->fresh(), 'https://portal.test/success', 'https://portal.test/cancel');

    expect($second)->toBe('https://checkout.stripe.com/c/pay/cs_test_second')
        ->and($fake->requests[2]['params']['line_items'][0]['price_data']['unit_amount'])->toBe(30000);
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

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    app(ConfirmInstallmentCheckoutSession::class)($installment, 'cs_test_123');

    expect($fake->requests)->toBeEmpty();
    Event::assertNotDispatched(InstallmentPaid::class);
});

it('books a Checkout Session exactly once across webhook and return URL even when status stays Partial', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , $installment] = m04InvoicedPlan(45_000);

    // Rate 450, Teilzahlung 150, Checkout 300, Rückgängig, Zahlung (Webhook + Erfolgs-URL).
    app(MarkInstallmentPaid::class)($installment, SettledVia::Transfer, '2026-08-18', null, amount: 15_000);
    $installment->update(['stripe_checkout_session_id' => 'cs_test_300']);
    app(UndoInstallmentPayment::class)($installment->fresh());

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
    expect($fresh->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $fresh->paid_amount)->toBe(30_000)
        ->and($fresh->remaining())->toBe(15_000);
    Event::assertNotDispatched(InstallmentPaid::class);
});

it('books a Checkout Session exactly once when return URL runs before webhook on a Partial rate', function () {
    Event::fake([InstallmentPaid::class]);
    [, , , $installment] = m04InvoicedPlan(45_000);
    $installment->update(['stripe_checkout_session_id' => 'cs_test_300_b']);

    $fake = new FakeStripeHttpClient([
        m04CheckoutSessionResponse(id: 'cs_test_300_b', paymentStatus: 'paid', amountTotal: 30_000),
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
    expect($fresh->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $fresh->paid_amount)->toBe(30_000)
        ->and($fresh->remaining())->toBe(15_000);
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

it('records a genuine Stripe checkout session even when paid_amount changed between load and lock, and reports overpayment on an already-paid rate', function () {
    Illuminate\Support\Facades\Exceptions::fake();
    [, , , $installment] = m04PlanWithInstallment(45_000);
    // Load the installment before a concurrent manual partial payment arrives.
    $stale = $installment->fresh();

    app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2026-08-19', 'PARTIAL', amount: 15_000);

    // Stripe paid 300 EUR for session cs_concurrent_1 — must NOT be silently dropped due to stale paid_amount.
    app(MarkInstallmentPaid::class)(
        $stale,
        SettledVia::Stripe,
        '2026-08-20',
        'pi_concurrent_1',
        amount: 30_000,
        checkoutSessionId: 'cs_concurrent_1',
    );

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $installment->fresh()->paid_amount)->toBe(45_000);

    // A second DISTINCT Stripe session arriving when the rate is already Paid must be reported (not silently ignored).
    app(MarkInstallmentPaid::class)(
        $stale,
        SettledVia::Stripe,
        '2026-08-20',
        'pi_overpay_2',
        amount: 30_000,
        checkoutSessionId: 'cs_overpay_2',
    );

    Illuminate\Support\Facades\Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'cs_overpay_2'));
});

it('scopes stripe_checkout_settlements deduplication per tenant', function () {
    [, , , $installment] = m04PlanWithInstallment(45_000);
    $installment->update(['stripe_checkout_session_id' => 'cs_shared_session']);

    // Another tenant already settled the same session_id string.
    Illuminate\Support\Facades\DB::table('stripe_checkout_settlements')->insert([
        'tenant_id' => '00000000-0000-4000-8000-000000000099',
        'session_id' => 'cs_shared_session',
        'payment_installment_id' => $installment->id,
        'created_at' => now(),
    ]);

    $fake = new FakeStripeHttpClient([m04CheckoutSessionResponse(id: 'cs_shared_session', paymentStatus: 'paid', amountTotal: 45_000)]);
    ApiRequestor::setHttpClient($fake);

    app(App\Payments\Actions\ConfirmInstallmentCheckoutSession::class)($installment->fresh(), 'cs_shared_session');

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $installment->fresh()->paid_amount)->toBe(45_000);
});
