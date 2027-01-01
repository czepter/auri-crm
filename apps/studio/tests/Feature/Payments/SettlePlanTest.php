<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Stripe\Exception\CardException;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/**
 * One plan with the three states the dialog decides over: a paid Anzahlung,
 * an issued and unpaid rate, and one nobody has issued.
 *
 * @return array{0: PaymentPlan, 1: PaymentInstallment, 2: PaymentInstallment, 3: PaymentInstallment}
 */
function threeStatePlan(): array
{
    $installment = invoiceablePlan();
    $plan = $installment->plan;

    $plan->installments()->whereKeyNot($installment->id)->delete();
    $plan->forceFill(['total' => 150_000])->save();

    $paid = $installment;
    $paid->forceFill(['amount' => 50_000, 'sort_order' => 0])->save();

    $issued = $plan->installments()->create([
        'amount' => 60_000,
        'due_on' => '2026-10-01',
        'sort_order' => 1,
    ]);

    $open = $plan->installments()->create([
        'amount' => 40_000,
        'due_on' => '2026-11-01',
        'sort_order' => 2,
    ]);

    app(IssueInvoice::class)($paid);
    app(MarkInstallmentPaid::class)($paid->fresh(), SettledVia::Transfer, '2026-09-02', 'ref');
    app(IssueInvoice::class)($issued);

    return [$plan->fresh(), $paid->fresh(), $issued->fresh(), $open->fresh()];
}

it('deletes the unissued rate, voids the issued one and keeps the paid one', function () {
    [$plan, $paid, $issued, $open] = threeStatePlan();

    app(SettlePaymentPlan::class)($plan, [], staffMember(StaffRole::Admin));

    expect(PaymentInstallment::query()->whereKey($open->id)->exists())->toBeFalse()
        ->and($issued->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and($issued->fresh()->invoice->cancellation_kind)->toBe(CancellationKind::Void)
        ->and($paid->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        // Was noch lebt, ist die behaltene Rate — und genau das ist die
        // Plansumme, weil der Summen-Trigger beides zusammen prüft.
        ->and($plan->fresh()->total)->toBe(50_000)
        ->and($plan->fresh()->settled_at)->not->toBeNull();
});

it('turns a credit decision into a Gutschrift', function () {
    [$plan, $paid] = threeStatePlan();

    app(SettlePaymentPlan::class)($plan, [
        $paid->public_id => ['action' => 'credit', 'amount' => 20_000],
    ], staffMember(StaffRole::Admin));

    $note = $paid->fresh()->invoice->creditNotes->sole();

    expect($note->amount)->toBe(20_000)
        ->and($note->number)->toStartWith('GS-')
        ->and($plan->fresh()->total)->toBe(50_000);
});

it('refuses a second settlement', function () {
    [$plan] = threeStatePlan();

    app(SettlePaymentPlan::class)($plan, []);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), []))
        ->toThrow(ValidationException::class);
});

it('keeps the first Stripe credit note when the second fails and never double-refunds on retry', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    try {
        $installment = invoiceablePlan();
        $plan = $installment->plan;
        $plan->installments()->whereKeyNot($installment->id)->delete();
        $plan->forceFill(['total' => 100_000])->save();

        $first = $installment;
        $first->forceFill(['amount' => 50_000, 'sort_order' => 0])->save();
        $second = $plan->installments()->create([
            'amount' => 50_000,
            'due_on' => '2026-10-01',
            'sort_order' => 1,
        ]);

        app(IssueInvoice::class)($first);
        app(MarkInstallmentPaid::class)($first->fresh(), SettledVia::Stripe, '2026-09-02', 'pi_first_1', checkoutSessionId: 'cs_first_1');
        app(IssueInvoice::class)($second);
        app(MarkInstallmentPaid::class)($second->fresh(), SettledVia::Stripe, '2026-09-03', 'pi_second_2', checkoutSessionId: 'cs_second_2');

        $decisions = [
            $first->public_id => ['action' => 'credit', 'amount' => 20_000],
            $second->public_id => ['action' => 'credit', 'amount' => 30_000],
        ];

        $firstRun = new FakeStripeHttpClient([
            ['status' => 200, 'body' => ['id' => 're_first_1', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
            ['status' => 402, 'body' => ['error' => ['type' => 'card_error', 'message' => 'Temporary refund error']]],
        ]);
        ApiRequestor::setHttpClient($firstRun);

        expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), $decisions, staffMember(StaffRole::Admin)))
            ->toThrow(CardException::class);

        // First refund succeeded at Stripe, so its credit note and number MUST survive.
        $kept = CreditNote::query()->where('invoice_id', $first->fresh()->invoice_id)->first();
        expect($kept)->not->toBeNull()
            ->and($kept->stripe_refund_id)->toBe('re_first_1')
            ->and($kept->amount)->toBe(20_000)
            ->and($plan->fresh()->settled_at)->toBeNull();

        // Retry with the same decisions: first rate must NOT be refunded again.
        $retry = new FakeStripeHttpClient([
            ['status' => 200, 'body' => ['id' => 're_second_2', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded']],
        ]);
        ApiRequestor::setHttpClient($retry);

        app(SettlePaymentPlan::class)($plan->fresh(), $decisions, staffMember(StaffRole::Admin));

        expect($retry->requests)->toHaveCount(1)
            ->and($retry->requests[0]['params']['payment_intent'])->toBe('pi_second_2')
            ->and(CreditNote::count())->toBe(2)
            ->and($plan->fresh()->settled_at)->not->toBeNull();
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('credits each paid rate on a multi-rate invoice independently and omits amount from the Stripe idempotency key', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    try {
        $installment = invoiceablePlan();
        $plan = $installment->plan;
        $plan->installments()->whereKeyNot($installment->id)->delete();
        $plan->forceFill(['total' => 100_000])->save();

        $first = $installment;
        $first->forceFill(['amount' => 50_000, 'sort_order' => 0])->save();
        $second = $plan->installments()->create([
            'amount' => 50_000,
            'due_on' => '2026-10-01',
            'sort_order' => 1,
        ]);

        // Both rates live on ONE invoice (#480); seed applied Stripe settlements directly to test independent credit notes.
        app(IssueInvoice::class)(collect([$first, $second]));
        $first->fresh()->update(['status' => PaymentInstallmentStatus::Paid, 'settled_via' => SettledVia::Stripe, 'paid_on' => '2026-09-02', 'paid_amount' => 50_000, 'payment_reference' => 'pi_multi_1']);
        $second->fresh()->update(['status' => PaymentInstallmentStatus::Paid, 'settled_via' => SettledVia::Stripe, 'paid_on' => '2026-09-03', 'paid_amount' => 50_000, 'payment_reference' => 'pi_multi_2']);
        StripeCheckoutSettlement::create(['session_id' => 'cs_multi_1', 'payment_installment_id' => $first->id, 'payment_intent_id' => 'pi_multi_1', 'amount' => 50_000, 'applied' => true]);
        StripeCheckoutSettlement::create(['session_id' => 'cs_multi_2', 'payment_installment_id' => $second->id, 'payment_intent_id' => 'pi_multi_2', 'amount' => 50_000, 'applied' => true]);

        $fake = new FakeStripeHttpClient([
            ['status' => 200, 'body' => ['id' => 're_multi_1', 'object' => 'refund', 'amount' => 20_000, 'status' => 'succeeded']],
            ['status' => 200, 'body' => ['id' => 're_multi_2', 'object' => 'refund', 'amount' => 30_000, 'status' => 'succeeded']],
        ]);
        ApiRequestor::setHttpClient($fake);

        app(SettlePaymentPlan::class)($plan->fresh(), [
            $first->public_id => ['action' => 'credit', 'amount' => 20_000],
            $second->public_id => ['action' => 'credit', 'amount' => 30_000],
        ], staffMember(StaffRole::Admin));

        // Both rates must get their own credit note (not skipped by shared invoice reason).
        expect(CreditNote::count())->toBe(2)
            ->and($fake->requests)->toHaveCount(2);

        // Idempotency key must NOT contain the amount.
        $headers0 = implode("\n", $fake->requests[0]['headers']);
        expect($headers0)->toContain("settle:{$plan->public_id}:{$first->public_id}")
            ->and($headers0)->not->toContain("settle:{$plan->public_id}:{$first->public_id}:20000");
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('refuses settling a plan with a dated amountless paid tick before issuing any credit note', function () {
    [$plan, $paid, , $open] = threeStatePlan();

    // Legacy dated amountless tick (status = paid, paid_on != null, paid_amount = 0, settled_via = null).
    $open->update([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_on' => '2026-08-10',
        'paid_amount' => 0,
        'settled_via' => null,
    ]);

    expect(fn () => app(SettlePaymentPlan::class)($plan->fresh(), [
        $paid->public_id => ['action' => 'credit', 'amount' => 20_000],
    ], staffMember(StaffRole::Admin)))->toThrow(ValidationException::class);

    // Must refuse upfront: no credit note created and paid tick NOT silently deleted.
    expect(CreditNote::count())->toBe(0)
        ->and(PaymentInstallment::query()->whereKey($open->id)->exists())->toBeTrue()
        ->and($plan->fresh()->settled_at)->toBeNull();
});

it('uses fresh locked installments inside IssueCreditNote so a concurrently recorded Stripe payment is refunded', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    try {
        $installment = invoiceablePlan();
        $plan = $installment->plan;
        $plan->installments()->whereKeyNot($installment->id)->delete();
        $plan->forceFill(['total' => 20_000])->save();
        $installment->forceFill(['amount' => 10_000, 'sort_order' => 0])->save();
        $second = $plan->installments()->create(['amount' => 10_000, 'due_on' => '2026-10-01', 'sort_order' => 1]);

        $invoice = app(IssueInvoice::class)(collect([$installment, $second]))->fresh();
        // Transfer on rate 1 first so pre-check passes; then load stale relation BEFORE Stripe settlement on rate 2 is written.
        app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2026-09-01', 'UEB-1');
        $staleInvoice = $invoice->fresh('installments');

        $second->fresh()->update(['status' => PaymentInstallmentStatus::Paid, 'settled_via' => SettledVia::Stripe, 'paid_on' => '2026-09-02', 'paid_amount' => 10_000, 'payment_reference' => 'pi_fresh_1']);
        StripeCheckoutSettlement::create(['session_id' => 'cs_fresh_1', 'payment_installment_id' => $second->id, 'payment_intent_id' => 'pi_fresh_1', 'amount' => 10_000, 'applied' => true]);

        $fake = new FakeStripeHttpClient([
            ['status' => 200, 'body' => ['id' => 're_fresh_1', 'object' => 'refund', 'amount' => 10_000, 'status' => 'succeeded']],
        ]);
        ApiRequestor::setHttpClient($fake);

        $note = app(IssueCreditNote::class)($staleInvoice, 10_000, 'Teilerstattung');

        expect($note->stripe_refund_id)->toBe('re_fresh_1')
            ->and($fake->requests)->toHaveCount(1);
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('returns existing credit note idempotently for a repeated settlementKey even when remaining is 0', function () {
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment)->fresh();
    app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2026-09-01', 'UEB-IDEM');

    $key = 'settle:plan-test:rate-test';
    $first = app(IssueCreditNote::class)($invoice->fresh(), $invoice->amount(), 'Abwicklung', settlementKey: $key);
    $second = app(IssueCreditNote::class)($invoice->fresh(), $invoice->amount(), 'Abwicklung', settlementKey: $key);

    expect($second->id)->toBe($first->id)
        ->and(CreditNote::count())->toBe(1);
});

it('turns a SettlePaymentPlan cache lock timeout into a ValidationException instead of 500', function () {
    $installment = invoiceablePlan();
    $plan = $installment->plan->fresh();

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->with("settle-payment-plan:{$plan->id}", 60)->once()->andReturn($lock);

    expect(fn () => app(SettlePaymentPlan::class)($plan, [], staffMember(StaffRole::Admin)))
        ->toThrow(ValidationException::class, __('payments.settleInProgress'));
});

it('writes no Gutschrift when an open Stripe session cannot be closed', function () {
    [$plan, $paid, $issued] = threeStatePlan();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_settle',
    ]);
    $issued->forceFill(['stripe_checkout_session_id' => 'cs_test_done'])->save();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 'cs_test_done', 'object' => 'checkout.session', 'status' => 'complete']],
    ]));

    expect(fn () => app(SettlePaymentPlan::class)($plan, [$paid->public_id => ['action' => 'credit', 'amount' => 50_000]], staffMember(StaffRole::Admin)))
        ->toThrow(ValidationException::class)
        ->and(CreditNote::query()->count())->toBe(0);
});

it('books no hanging refund when an open Stripe session cannot be closed', function () {
    [$plan, $paid, $issued] = threeStatePlan();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_settle',
    ]);
    $issued->forceFill(['stripe_checkout_session_id' => 'cs_test_done'])->save();
    CreditNoteRefundAttempt::create([
        'invoice_id' => $paid->invoice_id, 'refund_installment_id' => $paid->id, 'request_token' => 'hanging', 'amount' => 10_000, 'refund_amount' => 10_000, 'status' => 'pending',
        'steps' => [['step_key' => 'hanging:0', 'payment_intent_id' => 'pi_0', 'amount' => 10_000, 'status' => 'succeeded', 'stripe_refund_id' => 're_0']],
    ]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 200, 'body' => ['id' => 'cs_test_done', 'object' => 'checkout.session', 'status' => 'complete']],
    ]));

    expect(fn () => app(SettlePaymentPlan::class)($plan, [], staffMember(StaffRole::Admin)))
        ->toThrow(ValidationException::class)
        ->and(CreditNote::query()->count())->toBe(0);
});
