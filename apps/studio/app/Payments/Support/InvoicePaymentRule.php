<?php

namespace App\Payments\Support;

use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use Illuminate\Validation\ValidationException;
use Stripe\StripeClient;
use Throwable;

/**
 * AURIC-810: one payment path per invoice — either Stripe for the full unpaid
 * invoice amount, or manual payment(s), never mixed on the same invoice.
 */
final class InvoicePaymentRule
{
    /** Full invoice amount payable via Stripe Checkout, or null when Stripe is disallowed. */
    public static function stripePayableAmount(PaymentInstallment $installment): ?int
    {
        if ($installment->isCancelled() || $installment->plan === null || $installment->plan->isSettled()) {
            return null;
        }

        $invoice = $installment->invoice;

        if ($invoice === null) {
            return null;
        }

        if ($invoice->isCancelled() || $invoice->isImported() || ! $installment->isOwedInPortal()) {
            return null;
        }

        $invoice->loadMissing(['installments.stripeCheckoutSettlements', 'creditNotes']);

        if ($invoice->installments->count() !== 1) {
            return null;
        }

        if ($invoice->installments->contains(
            fn (PaymentInstallment $row) => $row->isCancelled() || $row->hasRecordedPayment() || $row->isStripeCheckoutSettled()
        )) {
            return null;
        }

        $payable = $invoice->amount() - $invoice->creditedAmount();

        if ($payable <= 0 || (int) $installment->amount !== $payable) {
            return null;
        }

        return $payable;
    }

    public static function allowsStripeCheckout(PaymentInstallment $installment): bool
    {
        return self::stripePayableAmount($installment) !== null;
    }

    /** Manual booking (Studio, API, MCP) is disallowed once any Stripe Checkout payment settled the invoice. */
    public static function allowsManualPayment(PaymentInstallment $installment): bool
    {
        $invoice = $installment->invoice;

        if ($invoice !== null) {
            $invoice->loadMissing('installments.stripeCheckoutSettlements');

            return ! $invoice->installments->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled());
        }

        return ! $installment->isStripeCheckoutSettled();
    }

    /**
     * Expires all open Stripe Checkout Sessions on the installment's invoice
     * before a manual booking commits. Refuses the manual booking if a Stripe
     * payment is already complete (including SEPA in-flight) or cannot be expired.
     */
    public static function expireOpenStripeSessions(PaymentInstallment $installment): void
    {
        $invoice = $installment->invoice;
        $rows = $invoice !== null
            ? $invoice->installments()->get()
            : collect([$installment]);

        $rowIds = $rows->pluck('id')->all();

        $tracked = StripeCheckoutSession::query()
            ->whereIn('payment_installment_id', $rowIds)
            ->get()
            ->keyBy('session_id');

        $sessionMap = [];

        foreach ($tracked as $sessionId => $record) {
            if ($record->expired_at === null) {
                $sessionMap[$sessionId] = $record->payment_installment_id;
            }
        }

        foreach ($rows as $row) {
            if ($row->stripe_checkout_session_id !== null && ! $tracked->has($row->stripe_checkout_session_id)) {
                $sessionMap[$row->stripe_checkout_session_id] = $row->id;
            }
        }

        if ($sessionMap === []) {
            return;
        }

        $secret = PaymentSettings::activeStripeSecretKey();

        if ($secret === null) {
            throw ValidationException::withMessages(['installment' => __('payments.manualBlockedByStripeExpireFailed')]);
        }

        $client = new StripeClient($secret);

        foreach ($sessionMap as $sessionId => $installmentId) {
            try {
                $session = $client->checkout->sessions->retrieve($sessionId);
            } catch (Throwable $e) {
                report($e);

                throw ValidationException::withMessages(['installment' => __('payments.manualBlockedByStripeExpireFailed')]);
            }

            if ($session->status === 'complete') {
                throw ValidationException::withMessages(['installment' => __('payments.manualBlockedByActiveStripe')]);
            }

            if ($session->status === 'open') {
                try {
                    $client->checkout->sessions->expire($sessionId);
                } catch (Throwable $e) {
                    report($e);

                    throw ValidationException::withMessages(['installment' => __('payments.manualBlockedByStripeExpireFailed')]);
                }
            }

            $existing = $tracked->get($sessionId);

            if ($existing !== null) {
                $existing->update(['expired_at' => now()]);
            } else {
                StripeCheckoutSession::query()->insertOrIgnore([
                    'tenant_id' => $installment->tenant_id,
                    'session_id' => $sessionId,
                    'payment_installment_id' => $installmentId,
                    'amount' => $installment->amount,
                    'expired_at' => now(),
                    'created_at' => now(),
                ]);
            }
        }
    }

    /**
     * Conflict kind when a Stripe Checkout payment cannot be applied to $current,
     * or null when it may settle the rate cleanly.
     */
    public static function stripeSettlementConflictKind(PaymentInstallment $current, int $incomingAmount): ?string
    {
        if ($current->status === PaymentInstallmentStatus::Cancelled || $current->invoice?->isCancelled()) {
            return 'cancelled';
        }

        if ($current->status === PaymentInstallmentStatus::Paid) {
            return 'overpaid';
        }

        $invoice = $current->invoice;

        if ($invoice !== null) {
            $invoice->loadMissing('installments.stripeCheckoutSettlements');
            $siblings = $invoice->installments;

            if ($siblings->contains(fn (PaymentInstallment $row) => $row->hasRecordedPayment() && ! $row->isStripeCheckoutSettled())) {
                return 'manual_exists';
            }

            if ($siblings->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled())) {
                return 'overpaid';
            }

            if ($incomingAmount > $current->remaining()) {
                return 'exceeds_remaining';
            }

            if ($siblings->count() !== 1 || $incomingAmount !== $invoice->amount()) {
                return 'amount_mismatch';
            }

            return null;
        }

        if ($current->hasRecordedPayment() && ! $current->isStripeCheckoutSettled()) {
            return 'manual_exists';
        }

        if ($incomingAmount > $current->remaining()) {
            return 'exceeds_remaining';
        }

        return null;
    }
}
