<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceAccessLink;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'portal_payment_status_enabled' => true,
        'tax_number' => '22/123/45678',
    ]);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/** @return array{0: ClientCase, 1: Invoice, 2: string} */
function linkedInvoice(): array
{
    Storage::fake('s3');
    Bus::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact(Contact::factory()->create(['street' => 'Gartenweg 4', 'postcode' => '22765', 'city' => 'Hamburg']), CaseContactRole::Primary);

    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 100_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100_000, 'due_on' => now()->addWeek()->toDateString()]);
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    $url = InvoiceAccessLink::issue($invoice);

    return [$project, $invoice, substr($url, strrpos($url, '/') + 1)];
}

it('opens the invoice without a session and starts none', function () {
    [, $invoice, $token] = linkedInvoice();

    $props = $this->get("/rechnung/{$token}")->assertOk()->viewData('page')['props'];

    expect($props['invoice']['id'])->toBe($invoice->public_id)
        ->and($props['urlBase'])->toBe("/rechnung/{$token}");
    $this->assertGuest('portal');
});

it('grants nothing beyond its own invoice', function () {
    [$project, $invoice, $token] = linkedInvoice();

    $this->get("/rechnung/{$token}")->assertOk();

    $this->get("/projekte/{$project->public_id}/zahlungen")->assertRedirect('/anmelden?ziel='.rawurlencode("/projekte/{$project->public_id}/zahlungen"));
    $this->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")->assertRedirect();
});

it('sends an old link through the sign-in to the same invoice', function () {
    [$project, $invoice, $token] = linkedInvoice();
    $path = "/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}";

    $this->travel(8)->days();

    $this->get("/rechnung/{$token}")->assertRedirect($path);
    $this->get($path)->assertRedirect('/anmelden?ziel='.rawurlencode($path));
    $this->get("/rechnung/{$token}/pdf")->assertNotFound();
});

it('honours the configured age limit', function () {
    [$project, $invoice, $token] = linkedInvoice();
    StudioSettings::current()->update(['portal_invoice_link_days' => 3]);

    $this->travel(2)->days();
    $this->get("/rechnung/{$token}")->assertOk();

    $this->travel(2)->days();
    $this->get("/rechnung/{$token}")->assertRedirect("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}");
});

it('404s an unknown token', function () {
    $this->get('/rechnung/'.str_repeat('a', 64))->assertNotFound();
});

it('404s while the payment-status switch is off', function () {
    [, , $token] = linkedInvoice();
    StudioSettings::query()->first()->update(['portal_payment_status_enabled' => false]);
    Cache::store('redis')->flush();

    $this->get("/rechnung/{$token}")->assertNotFound();
});

it('404s once the project is hidden from the portal', function () {
    [$project, , $token] = linkedInvoice();
    $project->update(['portal_visible' => false]);

    $this->get("/rechnung/{$token}")->assertNotFound();
});

it('starts a checkout for this invoice\'s own rate and for no other', function () {
    [$project, $invoice, $token] = linkedInvoice();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    Cache::store('redis')->flush();

    $sibling = PaymentInstallment::factory()->for($project->paymentPlan, 'plan')->create(['amount' => 500]);
    [, $other] = linkedInvoice();
    $foreign = $other->installments->first();

    $this->post("/rechnung/{$token}/zahlen/{$sibling->public_id}")->assertNotFound();
    $this->post("/rechnung/{$token}/zahlen/{$foreign->public_id}")->assertNotFound();

    $fake = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($fake);

    $this->post("/rechnung/{$token}/zahlen/{$invoice->installments->first()->public_id}")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');
    $this->assertGuest('portal');

    $params = $fake->requests[0]['params'];
    expect($params['success_url'])->toBe(url('/rechnung/zurueck').'?status=success&session_id={CHECKOUT_SESSION_ID}')
        ->and($params['cancel_url'])->toBe(url('/rechnung/zurueck').'?status=cancelled')
        ->and(json_encode($params))->not->toContain($token);
});

/** @return array{0: Invoice, 1: string, 2: PaymentInstallment} */
function payingInvoice(): array
{
    [, $invoice, $token] = linkedInvoice();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    Cache::store('redis')->flush();

    $installment = $invoice->installments->first();
    $installment->update(['stripe_checkout_session_id' => 'cs_test_1']);

    return [$invoice, $token, $installment];
}

function stripeSession(string $paymentStatus): array
{
    return ['status' => 200, 'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => $paymentStatus, 'amount_total' => 100000, 'mode' => 'payment', 'payment_intent' => 'pi_test_1']];
}

it('returns from Stripe to the invoice page it started from, and confirms the payment', function () {
    [$invoice, $token, $installment] = payingInvoice();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment']],
        stripeSession('paid'),
    ]));
    $installment->update(['stripe_checkout_session_id' => null]);

    $this->post("/rechnung/{$token}/zahlen/{$installment->public_id}");
    $this->get('/rechnung/zurueck?status=success&session_id=cs_test_1')->assertRedirect("/rechnung/{$token}");

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

it('returns to the portal invoice when the session does not know the link', function () {
    [$invoice, , $installment] = payingInvoice();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession('paid')]));

    $this->get('/rechnung/zurueck?status=success&session_id=cs_test_1')
        ->assertRedirect("/projekte/{$invoice->case->public_id}/zahlungen/{$invoice->public_id}");

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

it('returns a cancelled payment to the link, or to the start page without one', function () {
    [, $token, $installment] = payingInvoice();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment']],
    ]));

    $this->get('/rechnung/zurueck?status=cancelled')->assertRedirect('/');

    $this->post("/rechnung/{$token}/zahlen/{$installment->public_id}");
    $this->get('/rechnung/zurueck?status=cancelled')->assertRedirect("/rechnung/{$token}");
});

it('404s the checkout while Stripe is off', function () {
    [, $invoice, $token] = linkedInvoice();

    $this->post("/rechnung/{$token}/zahlen/{$invoice->installments->first()->public_id}")->assertNotFound();
});
