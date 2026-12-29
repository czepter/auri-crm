<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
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
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentOverdue;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\Studio\StripePaymentConflict;
use App\Portal\Screens\ReadClientNextStep;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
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
function h1mbSetup(array $amounts = [50_000]): array
{
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-H1MB']);
    $grossTotal = array_sum($amounts);
    $net = (int) round($grossTotal * 10_000 / 11_900);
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
function h1mbSession(string $id, string $status = 'open', string $paymentStatus = 'unpaid', int $amountTotal = 50_000, string $intent = 'pi_h1mb_1'): array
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

function h1mbWebhook(string $type, string $sessionId, int $amountTotal = 50_000, ?string $intent = 'pi_h1mb_wh', string $paymentStatus = 'paid'): void
{
    $job = new ProcessStripeWebhookEvent([
        'id' => 'evt_h1mb_'.uniqid(),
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

function h1mbAttemptManual($test, string $channel, PaymentInstallment $installment, int $amount = 50_000, string $reference = 'UEB-H1'): mixed
{
    $admin = staffMember(StaffRole::Admin);

    if ($channel === 'studio') {
        useSurface(Surface::ADMIN);

        return $test->actingAs($admin, 'staff')
            ->post("/raten/{$installment->public_id}/bezahlt", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'reference' => $reference,
                'amount' => $amount,
            ]);
    }

    if ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        $response = $test->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'h1mb-'.uniqid())
            ->postJson("/api/payment-installments/{$installment->public_id}/paid", [
                'paid_on' => '2026-08-20',
                'method' => 'transfer',
                'reference' => $reference,
                'amount' => $amount,
            ]);
        useSurface(Surface::ADMIN);

        return $response;
    }

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
    $result = CrmServer::tool($tool, [
        'installment' => $installment->public_id,
        'paid_on' => '2026-08-20',
        'method' => 'transfer',
        'reference' => $reference,
        'amount' => $amount,
    ]);
    useSurface(Surface::ADMIN);

    return $result;
}

// --- H1: async_payment_failed & unapplied conflicts must not permanently block manual booking ---

it('H1-1: allows manual booking across Studio, API, and MCP after checkout.session.async_payment_failed even though Stripe session stays complete', function (string $channel) {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_sepa', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    h1mbWebhook('checkout.session.completed', 'cs_h1_sepa', 50_000, 'pi_h1_sepa', 'unpaid');
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_sepa', 50_000, 'pi_h1_sepa', 'unpaid');

    // Stripe keeps session.status === 'complete' forever after async_payment_failed.
    $stripeFake = new FakeStripeHttpClient([h1mbSession('cs_h1_sepa', 'complete', 'unpaid', 50_000, 'pi_h1_sepa')]);
    ApiRequestor::setHttpClient($stripeFake);

    $response = h1mbAttemptManual($this, $channel, $r1->fresh(), 50_000, 'UEB-AFTER-FAIL');

    if ($channel === 'studio') {
        $response->assertSessionHasNoErrors();
    } elseif ($channel === 'api') {
        $response->assertOk();
    } else {
        $response->assertOk();
    }

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(50_000)
        ->and($r1->fresh()->settled_via)->toBe(SettledVia::Transfer)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-AFTER-FAIL');
})->with(['studio', 'api', 'mcp']);

it('H1-2 / M-B-4: re-enables Stripe Checkout and removes processing notice after checkout.session.async_payment_failed', function () {
    [$project, $contact, , [$r1], [$inv1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_retry_old', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    h1mbWebhook('checkout.session.completed', 'cs_h1_retry_old', 50_000, 'pi_h1_retry_old', 'unpaid');
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_retry_old', 50_000, 'pi_h1_retry_old', 'unpaid');

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $invoicePage = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($overview['plan']['installments'][0]['stripeProcessing'])->toBeFalse()
        ->and($overview['plan']['installments'][0]['stripePayable'])->toBeTrue()
        ->and($overview['payableIds'])->toContain($r1->public_id)
        ->and($invoicePage['paymentProcessing'])->toBeFalse()
        ->and($invoicePage['payInstallmentId'])->toBe($r1->public_id);

    $fake = new FakeStripeHttpClient([h1mbSession('cs_h1_retry_new', 'open', 'unpaid', 50_000)]);
    ApiRequestor::setHttpClient($fake);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_h1_retry_new');

    expect($r1->fresh()->stripe_checkout_session_id)->toBe('cs_h1_retry_new');
});

it('H1-3: keeps manual booking refused across Studio, API, and MCP while complete+unpaid Stripe payment is still processing', function (string $channel) {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_proc', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    h1mbWebhook('checkout.session.completed', 'cs_h1_proc', 50_000, 'pi_h1_proc', 'unpaid');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_proc', 'complete', 'unpaid', 50_000, 'pi_h1_proc')]));

    $response = h1mbAttemptManual($this, $channel, $r1->fresh(), 50_000, 'UEB-DURING-PROC');

    if ($channel === 'studio') {
        $response->assertSessionHasErrors('installment');
    } elseif ($channel === 'api') {
        $response->assertUnprocessable()->assertJsonValidationErrors('installment');
    } else {
        $response->assertHasErrors();
    }

    expect((int) $r1->fresh()->paid_amount)->toBe(0)
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced);
})->with(['studio', 'api', 'mcp']);

it('H1-4: keeps manual booking refused across Studio, API, and MCP when session is complete+paid and webhook has not arrived yet', function (string $channel) {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_paid_no_wh', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_paid_no_wh', 'complete', 'paid', 50_000, 'pi_h1_paid')]));

    $response = h1mbAttemptManual($this, $channel, $r1->fresh(), 50_000, 'UEB-BEFORE-WH');

    if ($channel === 'studio') {
        $response->assertSessionHasErrors('installment');
    } elseif ($channel === 'api') {
        $response->assertUnprocessable()->assertJsonValidationErrors('installment');
    } else {
        $response->assertHasErrors();
    }

    expect((int) $r1->fresh()->paid_amount)->toBe(0);
})->with(['studio', 'api', 'mcp']);

it('H1-5: allows manual booking across Studio, API, and MCP when a complete session is already recorded as an unapplied conflict and keeps the conflict visible to Studio', function (string $channel) {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_mismatch', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Incoming Stripe payment with mismatched amount -> recorded as unapplied conflict (applied = false).
    h1mbWebhook('checkout.session.completed', 'cs_h1_mismatch', 30_000, 'pi_h1_mismatch', 'paid');

    $conflictBefore = StripeCheckoutSettlement::query()->where('session_id', 'cs_h1_mismatch')->sole();
    expect($conflictBefore->applied)->toBeFalse()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);

    // Stripe still reports status=complete for cs_h1_mismatch.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_mismatch', 'complete', 'paid', 30_000, 'pi_h1_mismatch')]));

    $response = h1mbAttemptManual($this, $channel, $r1->fresh(), 50_000, 'UEB-AFTER-CONFLICT');

    if ($channel === 'studio') {
        $response->assertSessionHasNoErrors();
    } elseif ($channel === 'api') {
        $response->assertOk();
    } else {
        $response->assertOk();
    }

    $conflictAfter = StripeCheckoutSettlement::query()->where('session_id', 'cs_h1_mismatch')->sole();
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($r1->fresh()->settled_via)->toBe(SettledVia::Transfer)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-AFTER-CONFLICT')
        ->and($conflictAfter->applied)->toBeFalse()
        ->and($conflictAfter->payment_intent_id)->toBe('pi_h1_mismatch')
        ->and($conflictAfter->amount)->toBe(30_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
})->with(['studio', 'api', 'mcp']);

it('H1-6a: handles swapped webhook order where async_payment_failed arrives before checkout.session.completed (unpaid)', function () {
    [$project, $contact, , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_swap', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Out-of-order: failed arrives first, then completed (unpaid) arrives later.
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_swap', 50_000, 'pi_h1_swap', 'unpaid');
    h1mbWebhook('checkout.session.completed', 'cs_h1_swap', 50_000, 'pi_h1_swap', 'unpaid');

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    expect($overview['plan']['installments'][0]['stripeProcessing'])->toBeFalse()
        ->and($overview['plan']['installments'][0]['stripePayable'])->toBeTrue();

    // Manual booking must also succeed without calling Stripe on the already-failed session.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([]));
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-SWAP');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

it('H1-6b: handles duplicate async_payment_failed webhooks idempotently', function () {
    Event::fake([InstallmentOverdue::class]);
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_dup', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_dup', 50_000, 'pi_h1_dup', 'unpaid');
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_dup', 50_000, 'pi_h1_dup', 'unpaid');

    Event::assertDispatchedTimes(InstallmentOverdue::class, 1);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([]));
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-DUP-FAIL');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

it('H1-6c: ignores late async_payment_failed when the same session already settled the invoice via Stripe', function () {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_settled_swap', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    h1mbWebhook('checkout.session.async_payment_succeeded', 'cs_h1_settled_swap', 50_000, 'pi_h1_settled', 'paid');
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_settled_swap', 50_000, 'pi_h1_settled', 'unpaid');

    expect(StripeCheckoutSession::query()->where('session_id', 'cs_h1_settled_swap')->sole()->failed_at)->toBeNull();

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-BLOCK'))
        ->toThrow(ValidationException::class);
});

it('H1-7a: refuses manual booking when failed-webhook has not arrived yet and Stripe returns complete+unpaid', function () {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_no_fail_wh', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // No webhook arrived yet; Stripe says complete + unpaid.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_no_fail_wh', 'complete', 'unpaid', 50_000, 'pi_no_wh')]));

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-TOO-EARLY'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByActiveStripe'));

    expect((int) $r1->fresh()->paid_amount)->toBe(0);
});

it('H1-7b: refuses manual booking when Stripe session retrieve fails', function () {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_err', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['message' => 'Stripe API error', 'type' => 'api_error']]],
    ]));

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-ERR'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByStripeExpireFailed'));

    expect((int) $r1->fresh()->paid_amount)->toBe(0);
});

it('H1-8: never loses late Stripe money arriving after manual booking following async_payment_failed', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_h1_late', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    h1mbWebhook('checkout.session.completed', 'cs_h1_late', 50_000, 'pi_h1_late', 'unpaid');
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_h1_late', 50_000, 'pi_h1_late', 'unpaid');

    // Studio records a manual partial payment (200 EUR).
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([]));
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-MANUAL-200', actor: $admin, amount: 20_000);

    // Late Stripe money arrives anyway for cs_h1_late -> must be captured as unapplied conflict + Studio notice.
    h1mbWebhook('checkout.session.async_payment_succeeded', 'cs_h1_late', 50_000, 'pi_h1_late_money', 'paid');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_h1_late')->sole();
    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_h1_late_money')
        ->and($settlement->amount)->toBe(50_000)
        ->and($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $r1->fresh()->paid_amount)->toBe(20_000)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-MANUAL-200')
        ->and(PaymentPlanData::fromModel($plan->fresh(['installments']))->openTotal)->toBe(30_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);

    Bus::assertDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StripePaymentConflict);
});

// --- M-B: while a Stripe payment is processing, client cannot pay again and sees "Zahlung wird verarbeitet" ---

it('M-B-1a: blocks paying again in Portal overview, invoice page, next-step, and server action while Stripe payment is processing', function () {
    [$project, $contact, , [$r1], [$inv1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_mb_proc', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    h1mbWebhook('checkout.session.completed', 'cs_mb_proc', 50_000, 'pi_mb_proc', 'unpaid');

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $invoicePage = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $nextSteps = app(ReadClientNextStep::class)($project->fresh(), $contact, PortalPaymentPlanData::forCase($project->fresh()), []);

    expect($overview['plan']['installments'][0]['stripeProcessing'])->toBeTrue()
        ->and($overview['plan']['installments'][0]['stripePayable'])->toBeFalse()
        ->and($overview['payableIds'])->not->toContain($r1->public_id)
        ->and($invoicePage['paymentProcessing'])->toBeTrue()
        ->and($invoicePage['payInstallmentId'])->toBeNull()
        ->and(collect($nextSteps)->where('kind', 'installment')->all())->toBeEmpty();

    $fake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fake);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/zahlungen/{$r1->public_id}/jetzt-zahlen")
        ->assertNotFound();

    expect(fn () => app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel'))
        ->toThrow(ValidationException::class);

    expect($fake->requests)->toBeEmpty();
});

it('M-B-1b: marks session processing on Stripe return redirect (complete+unpaid) and shows processing status before webhook arrives', function () {
    [$project, $contact, , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_mb_return', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    useSurface(Surface::PORTAL);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbSession('cs_mb_return', 'complete', 'unpaid', 50_000, 'pi_mb_return'),
    ]));

    $page = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen?status=success&session_id=cs_mb_return")
        ->assertOk()
        ->viewData('page')['props'];

    expect($page['paymentStatus'])->toBe('processing')
        ->and($page['plan']['installments'][0]['stripeProcessing'])->toBeTrue()
        ->and($page['plan']['installments'][0]['stripePayable'])->toBeFalse()
        ->and($page['payableIds'])->not->toContain($r1->public_id)
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_mb_return')->sole()->processing_at)->not->toBeNull();
});

it('M-B-1c: refuses creating a second Checkout Session when another tab already completed the first session at Stripe before webhook arrives', function () {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_mb_tab1', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Tab 1 submitted SEPA on Stripe (status=complete, payment_status=unpaid), webhook not yet arrived; Tab 2 tries to start checkout.
    $tab2Fake = new FakeStripeHttpClient([h1mbSession('cs_mb_tab1', 'complete', 'unpaid', 50_000, 'pi_mb_tab1')]);
    ApiRequestor::setHttpClient($tab2Fake);

    expect(fn () => app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel'))
        ->toThrow(ValidationException::class);

    expect($tab2Fake->requests)->toHaveCount(1)
        ->and($tab2Fake->requests[0]['method'])->toBe('get')
        ->and($r1->fresh()->stripe_checkout_session_id)->toBe('cs_mb_tab1')
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_mb_tab1')->sole()->processing_at)->not->toBeNull();
});

it('M-B-2: expires any other still-open Checkout Session on the same invoice when a session enters processing', function () {
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_mb_first', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Simulate a second open session on the same invoice (e.g. opened earlier).
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_mb_other_open',
        'payment_installment_id' => $r1->id,
        'amount' => 50_000,
    ]);

    $expireFake = new FakeStripeHttpClient([
        h1mbSession('cs_mb_other_open', 'open', 'unpaid', 50_000),
        h1mbSession('cs_mb_other_open', 'expired', 'unpaid', 50_000),
    ]);
    ApiRequestor::setHttpClient($expireFake);

    h1mbWebhook('checkout.session.completed', 'cs_mb_first', 50_000, 'pi_mb_first', 'unpaid');

    expect($expireFake->requests)->toHaveCount(2)
        ->and($expireFake->requests[1]['method'])->toBe('post')
        ->and($expireFake->requests[1]['url'])->toContain('/v1/checkout/sessions/cs_mb_other_open/expire')
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_mb_other_open')->sole()->expired_at)->not->toBeNull()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_mb_first')->sole()->processing_at)->not->toBeNull();
});

it('M-B-3: transitions cleanly from processing to Paid when checkout.session.async_payment_succeeded arrives', function () {
    [$project, $contact, , [$r1], [$inv1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_mb_ok', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    h1mbWebhook('checkout.session.completed', 'cs_mb_ok', 50_000, 'pi_mb_ok', 'unpaid');
    h1mbWebhook('checkout.session.async_payment_succeeded', 'cs_mb_ok', 50_000, 'pi_mb_ok', 'paid');

    useSurface(Surface::PORTAL);
    $overview = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    $invoicePage = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($overview['plan']['installments'][0]['stripeProcessing'])->toBeFalse()
        ->and($overview['plan']['installments'][0]['stripePayable'])->toBeFalse()
        ->and($invoicePage['paymentProcessing'])->toBeFalse()
        ->and($invoicePage['payInstallmentId'])->toBeNull();
});

it('M-B-5: records late payment from a second session as unapplied conflict with Studio notification instead of losing money', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , , [$r1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_mb_s1', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_mb_s2',
        'payment_installment_id' => $r1->id,
        'amount' => 50_000,
    ]);

    // First session succeeds and settles invoice; second session pays late anyway.
    h1mbWebhook('checkout.session.async_payment_succeeded', 'cs_mb_s1', 50_000, 'pi_mb_s1', 'paid');
    h1mbWebhook('checkout.session.completed', 'cs_mb_s2', 50_000, 'pi_mb_s2_late', 'paid');

    $s1 = StripeCheckoutSettlement::query()->where('session_id', 'cs_mb_s1')->sole();
    $s2 = StripeCheckoutSettlement::query()->where('session_id', 'cs_mb_s2')->sole();

    expect($s1->applied)->toBeTrue()
        ->and($s2->applied)->toBeFalse()
        ->and($s2->payment_intent_id)->toBe('pi_mb_s2_late')
        ->and($s2->amount)->toBe(50_000)
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// --- N-3a: CancelInvoice & SettlePaymentPlan must respect open and processing Stripe sessions ---

it('N-3a: CancelInvoice expires open Stripe sessions and blocks while an async Stripe payment is processing', function () {
    [, , , [$r1], [$inv1]] = h1mbSetup([50_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_test_cancel_open', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    // Processing session must block CancelInvoice.
    h1mbWebhook('checkout.session.completed', 'cs_test_cancel_open', 50_000, 'pi_cancel_proc', 'unpaid');

    expect(fn () => app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Korrektur'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByActiveStripe'));

    expect($inv1->fresh()->isCancelled())->toBeFalse();

    // After async failure, a new open session must be expired before CancelInvoice succeeds.
    h1mbWebhook('checkout.session.async_payment_failed', 'cs_test_cancel_open', 50_000, 'pi_cancel_proc', 'unpaid');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([h1mbSession('cs_test_cancel_open2', 'open', 'unpaid', 50_000)]));
    app(CreateInstallmentCheckoutSession::class)($r1->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    $expireFake = new FakeStripeHttpClient([
        h1mbSession('cs_test_cancel_open2', 'open', 'unpaid', 50_000),
        h1mbSession('cs_test_cancel_open2', 'expired', 'unpaid', 50_000),
    ]);
    ApiRequestor::setHttpClient($expireFake);

    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Korrektur');

    expect($inv1->fresh()->isCancelled())->toBeTrue()
        ->and($expireFake->requests)->toHaveCount(2)
        ->and($expireFake->requests[1]['url'])->toContain('/v1/checkout/sessions/cs_test_cancel_open2/expire')
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_test_cancel_open2')->sole()->expired_at)->not->toBeNull();
});

it('N-3a: SettlePaymentPlan blocks processing Stripe payments and preserves uninvoiced Stripe session rows so late webhooks raise StripePaymentConflict', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    $project = bookedContactProject();
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 50_000]);
    $rate = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 50_000, 'due_on' => '2026-08-25']);

    // Uninvoiced installment with an active Stripe session (e.g. legacy pre-invoice flow).
    $rate->update(['stripe_checkout_session_id' => 'cs_test_settle_uninv']);
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_test_settle_uninv',
        'payment_installment_id' => $rate->id,
        'amount' => 50_000,
        'processing_at' => now(),
    ]);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [], $admin))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByActiveStripe'));

    expect($plan->fresh()->isSettled())->toBeFalse();

    // Clear processing_at so the session is merely open -> SettlePaymentPlan expires it and cancels (not deletes) the rate.
    StripeCheckoutSession::query()->where('session_id', 'cs_test_settle_uninv')->update(['processing_at' => null]);

    $expireFake = new FakeStripeHttpClient([
        h1mbSession('cs_test_settle_uninv', 'open', 'unpaid', 50_000),
        h1mbSession('cs_test_settle_uninv', 'expired', 'unpaid', 50_000),
    ]);
    ApiRequestor::setHttpClient($expireFake);

    app(SettlePaymentPlan::class)($plan->fresh(), [], $admin);

    expect($plan->fresh()->isSettled())->toBeTrue()
        ->and($rate->fresh())->not->toBeNull()
        ->and($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_test_settle_uninv')->sole()->expired_at)->not->toBeNull();

    // A late Stripe payment webhook must NOT throw RuntimeException; it records a conflict and notifies the studio.
    h1mbWebhook('checkout.session.completed', 'cs_test_settle_uninv', 50_000, 'pi_late_settle', 'paid');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_test_settle_uninv')->sole();
    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_late_settle')
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});

// --- N-3b: Historical / mode-mismatched / disabled-Stripe / revoked-key sessions ---

function h1mbStripeError(int $status, string $code, string $type = 'invalid_request_error'): array
{
    return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $code, 'type' => $type]]];
}

function h1mbNetworkErrorClient(): ClientInterface
{
    return new class implements ClientInterface
    {
        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            throw new ApiConnectionException('Network connection refused');
        }
    };
}

it('N-3b: unblocks stale same-mode sessions when Stripe is disabled or key is revoked (401/403) across manual payment, cancellation, and settlement while preserving conflict trace', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1, $r2, $r3, $r4], [$inv1, $inv2, $inv3]] = h1mbSetup([50_000, 40_000, 30_000, 20_000]);

    // Same mode (live + cs_live_), Stripe disabled, stored key still present (revoked 401):
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => false,
        'payments_stripe_mode' => 'live',
        'payments_stripe_live_publishable_key' => 'pk_live_revoked',
        'payments_stripe_live_secret_key' => 'sk_live_revoked',
    ]);
    Cache::store('redis')->flush();

    // 1a. Fresh (<25h) live session + disabled Stripe + 401 -> still blocked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_disabled_401',
        'payment_installment_id' => $r1->id,
        'amount' => 50_000,
        'created_at' => now()->subHours(2),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(401, 'api_key_expired', 'authentication_error'),
    ]));

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-FRESH'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByStripeExpireFailed'));

    // 1b. Stale (>25h) live session + disabled Stripe + 401 -> manual payment unblocked & row kept for late webhook conflict.
    StripeCheckoutSession::query()->where('session_id', 'cs_live_disabled_401')->update(['created_at' => now()->subHours(26)]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(401, 'api_key_expired', 'authentication_error'),
    ]));

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-STALE-401');
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_disabled_401')->sole()->expired_at)->not->toBeNull();

    h1mbWebhook('checkout.session.completed', 'cs_live_disabled_401', 50_000, 'pi_late_401', 'paid');
    expect(StripeCheckoutSettlement::query()->where('session_id', 'cs_live_disabled_401')->sole()->applied)->toBeFalse()
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);

    // 2. Stale (>25h) live session + disabled Stripe + 403 PermissionException -> CancelInvoice unblocked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_disabled_403',
        'payment_installment_id' => $r2->id,
        'amount' => 40_000,
        'created_at' => now()->subHours(26),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(403, 'permission_denied', 'invalid_request_error'),
    ]));

    app(CancelInvoice::class)($inv2->fresh(), CancellationKind::Correction, 'Korrektur');
    expect($inv2->fresh()->isCancelled())->toBeTrue()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_disabled_403')->sole()->expired_at)->not->toBeNull();

    // 3. Stale (>25h) live session + disabled Stripe + network error -> CancelInvoice unblocked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_disabled_net',
        'payment_installment_id' => $r3->id,
        'amount' => 30_000,
        'created_at' => now()->subHours(26),
    ]);
    ApiRequestor::setHttpClient(h1mbNetworkErrorClient());

    app(CancelInvoice::class)($inv3->fresh(), CancellationKind::Correction, 'Korrektur');
    expect($inv3->fresh()->isCancelled())->toBeTrue()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_disabled_net')->sole()->expired_at)->not->toBeNull();

    // 4. Stale (>25h) live session + ENABLED Stripe + revoked key (401) -> SettlePaymentPlan unblocked.
    StudioSettings::query()->first()->update(['payments_stripe_enabled' => true]);
    Cache::store('redis')->flush();

    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_enabled_401',
        'payment_installment_id' => $r4->id,
        'amount' => 20_000,
        'created_at' => now()->subHours(26),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(401, 'api_key_expired', 'authentication_error'),
    ]));

    app(SettlePaymentPlan::class)($plan->fresh(), [], $admin);
    expect($plan->fresh()->isSettled())->toBeTrue()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_enabled_401')->sole()->expired_at)->not->toBeNull();
});

it('N-3b: keeps blocking when Stripe is active with transient network error, when valid key reports complete, or when SEPA is processing', function () {
    [, , , [$r1, $r2, $r3]] = h1mbSetup([50_000, 40_000, 30_000]);

    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'live',
        'payments_stripe_live_publishable_key' => 'pk_live_ok',
        'payments_stripe_live_secret_key' => 'sk_live_ok',
    ]);
    Cache::store('redis')->flush();

    // 1. Active Stripe + stale (>25h) session + transient network error -> MUST still block.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_active_net',
        'payment_installment_id' => $r1->id,
        'amount' => 50_000,
        'created_at' => now()->subHours(30),
    ]);
    ApiRequestor::setHttpClient(h1mbNetworkErrorClient());

    expect(fn () => app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-NET'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByStripeExpireFailed'));

    // 2. Disabled Stripe + stale (>25h) session + VALID key returning status=complete -> MUST still block (no double booking).
    StudioSettings::query()->first()->update(['payments_stripe_enabled' => false]);
    Cache::store('redis')->flush();

    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_disabled_complete',
        'payment_installment_id' => $r2->id,
        'amount' => 40_000,
        'created_at' => now()->subHours(30),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbSession('cs_live_disabled_complete', 'complete', 'paid', 40_000),
    ]));

    expect(fn () => app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-DOUBLE'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByActiveStripe'));

    // 3. In-flight SEPA payment (processing_at set) -> ALWAYS blocks even if >25h, Stripe disabled, and key revoked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_sepa_old',
        'payment_installment_id' => $r3->id,
        'amount' => 30_000,
        'processing_at' => now()->subHours(40),
        'created_at' => now()->subHours(40),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([]));

    expect(fn () => app(MarkInstallmentPaid::class)($r3->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-SEPA'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByActiveStripe'));
});

it('N-3b: handles restricted keys (rk_live_ and rk_test_) and account-switch 404 identically to sk_ keys', function () {
    [, , , [$r1, $r2, $r3]] = h1mbSetup([50_000, 40_000, 30_000]);

    // 1. rk_live_ key + fresh cs_test_ session -> unblocked immediately without calling live API.
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'live',
        'payments_stripe_live_publishable_key' => 'pk_live_rk',
        'payments_stripe_live_secret_key' => 'rk_live_abc123',
    ]);
    Cache::store('redis')->flush();

    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_test_before_rk_live',
        'payment_installment_id' => $r1->id,
        'amount' => 50_000,
        'created_at' => now()->subHours(1),
    ]);
    $liveFake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($liveFake);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-RKLIVE');
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($liveFake->requests)->toBeEmpty()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_test_before_rk_live')->sole()->expired_at)->not->toBeNull();

    // 2. rk_live_ key + stale cs_live_ returning 404 resource_missing (account switched) -> unblocked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_other_account',
        'payment_installment_id' => $r2->id,
        'amount' => 40_000,
        'created_at' => now()->subHours(30),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(404, 'resource_missing'),
    ]));

    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-404');
    expect($r2->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_other_account')->sole()->expired_at)->not->toBeNull();

    // 3. rk_test_ key + cs_live_ session without any stored live key: fresh blocks without calling test API, stale unblocks without calling test API.
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_rk',
        'payments_stripe_test_secret_key' => 'rk_test_abc123',
        'payments_stripe_live_secret_key' => null,
    ]);
    Cache::store('redis')->flush();

    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_in_rk_test',
        'payment_installment_id' => $r3->id,
        'amount' => 30_000,
        'created_at' => now()->subHours(2),
    ]);
    $testFake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($testFake);

    expect(fn () => app(MarkInstallmentPaid::class)($r3->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-RKTEST-FRESH'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByStripeExpireFailed'));
    expect($testFake->requests)->toBeEmpty();

    StripeCheckoutSession::query()->where('session_id', 'cs_live_in_rk_test')->update(['created_at' => now()->subHours(26)]);

    app(MarkInstallmentPaid::class)($r3->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-RKTEST-STALE');
    expect($r3->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($testFake->requests)->toBeEmpty()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_in_rk_test')->sole()->expired_at)->not->toBeNull();
});

it('Stripe test-mode (1) & (3): uses stored live key for cs_live_ sessions even in test mode while preserving >25h unblock without key or on 401/403/network error', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $plan, [$r1, $r2, $r3, $r4, $r5, $r6], [$inv1, $inv2, $inv3, $inv4, $inv5]] = h1mbSetup([50_000, 40_000, 30_000, 25_000, 20_000, 15_000]);

    // Studio is in TEST mode, but has a valid sk_live_ key stored.
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
        'payments_stripe_live_publishable_key' => 'pk_live_stored',
        'payments_stripe_live_secret_key' => 'sk_live_stored_secret',
    ]);
    Cache::store('redis')->flush();

    // (1a) Fresh (<25h) cs_live_ session in test mode -> expires immediately via stored sk_live_ key.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_fresh_in_test_mode',
        'payment_installment_id' => $r1->id,
        'amount' => 50_000,
        'created_at' => now()->subHours(2),
    ]);
    $expireFake = new FakeStripeHttpClient([
        h1mbSession('cs_live_fresh_in_test_mode', 'open', 'unpaid', 50_000),
        h1mbSession('cs_live_fresh_in_test_mode', 'expired', 'unpaid', 50_000),
    ]);
    ApiRequestor::setHttpClient($expireFake);

    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-LIVE-IN-TEST');
    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($expireFake->requests)->toHaveCount(2)
        ->and($expireFake->requests[0]['headers'])->toContain('Authorization: Bearer sk_live_stored_secret')
        ->and($expireFake->requests[1]['url'])->toContain('/v1/checkout/sessions/cs_live_fresh_in_test_mode/expire');

    // (1b) Stale (>25h) cs_live_ session in test mode with stored rk_live_ key returning complete -> MUST block (no double booking).
    StudioSettings::query()->first()->update([
        'payments_stripe_live_secret_key' => 'rk_live_stored_secret',
    ]);
    Cache::store('redis')->flush();

    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_complete_in_test_mode',
        'payment_installment_id' => $r2->id,
        'amount' => 40_000,
        'created_at' => now()->subHours(30),
    ]);
    $completeFake = new FakeStripeHttpClient([
        h1mbSession('cs_live_complete_in_test_mode', 'complete', 'paid', 40_000),
    ]);
    ApiRequestor::setHttpClient($completeFake);

    expect(fn () => app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-DOUBLE-TESTMODE'))
        ->toThrow(ValidationException::class, __('payments.manualBlockedByActiveStripe'));
    expect($completeFake->requests)->toHaveCount(1)
        ->and($completeFake->requests[0]['headers'])->toContain('Authorization: Bearer rk_live_stored_secret');

    // (3a) Test mode + cs_live_ + revoked live key (401) + >25h -> CancelInvoice NOT permanently blocked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_testmode_401',
        'payment_installment_id' => $r3->id,
        'amount' => 30_000,
        'created_at' => now()->subHours(26),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(401, 'api_key_expired', 'authentication_error'),
    ]));

    app(CancelInvoice::class)($inv3->fresh(), CancellationKind::Correction, 'Korrektur');
    expect($inv3->fresh()->isCancelled())->toBeTrue()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_testmode_401')->sole()->expired_at)->not->toBeNull();

    // (3b) Test mode + cs_live_ + forbidden live key (403) + >25h -> CancelInvoice NOT permanently blocked.
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_testmode_403',
        'payment_installment_id' => $r4->id,
        'amount' => 25_000,
        'created_at' => now()->subHours(26),
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        h1mbStripeError(403, 'permission_denied', 'invalid_request_error'),
    ]));

    app(CancelInvoice::class)($inv4->fresh(), CancellationKind::Correction, 'Korrektur');
    expect($inv4->fresh()->isCancelled())->toBeTrue()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_testmode_403')->sole()->expired_at)->not->toBeNull();

    // (3c) Disabled Stripe in test mode + cs_live_ + live key + network error + >25h -> CancelInvoice NOT permanently blocked.
    StudioSettings::query()->first()->update(['payments_stripe_enabled' => false]);
    Cache::store('redis')->flush();

    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_testmode_net',
        'payment_installment_id' => $r5->id,
        'amount' => 20_000,
        'created_at' => now()->subHours(26),
    ]);
    ApiRequestor::setHttpClient(h1mbNetworkErrorClient());

    app(CancelInvoice::class)($inv5->fresh(), CancellationKind::Correction, 'Korrektur');
    expect($inv5->fresh()->isCancelled())->toBeTrue()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_testmode_net')->sole()->expired_at)->not->toBeNull();

    // (3d) Test mode + cs_live_ WITHOUT stored live key + >25h -> SettlePaymentPlan NOT permanently blocked.
    StudioSettings::query()->first()->update([
        'payments_stripe_live_secret_key' => null,
    ]);
    Cache::store('redis')->flush();

    // Mark r2's earlier complete session failed/expired so only r6 is open on $plan for settlement test.
    StripeCheckoutSession::query()->where('session_id', 'cs_live_complete_in_test_mode')->update(['expired_at' => now()]);
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_testmode_nokey',
        'payment_installment_id' => $r6->id,
        'amount' => 15_000,
        'created_at' => now()->subHours(26),
    ]);
    $noKeyFake = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($noKeyFake);

    app(SettlePaymentPlan::class)($plan->fresh(), [], $admin);
    expect($plan->fresh()->isSettled())->toBeTrue()
        ->and($noKeyFake->requests)->toBeEmpty()
        ->and(StripeCheckoutSession::query()->where('session_id', 'cs_live_testmode_nokey')->sole()->expired_at)->not->toBeNull();

    // Late webhook arriving after >25h unblock must create an unapplied StripeCheckoutSettlement conflict and notify the studio.
    h1mbWebhook('checkout.session.completed', 'cs_live_testmode_nokey', 15_000, 'pi_late_nokey', 'paid');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_live_testmode_nokey')->sole();
    expect($settlement->applied)->toBeFalse()
        ->and($settlement->payment_intent_id)->toBe('pi_late_nokey')
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);
});
