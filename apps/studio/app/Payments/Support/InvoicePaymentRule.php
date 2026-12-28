<?php

namespace App\Payments\Support;

use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use Illuminate\Support\Facades\DB;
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

        $invoice->loadMissing(['installments.stripeCheckoutSettlements', 'installments.stripeCheckoutSessions', 'creditNotes']);

        if ($invoice->installments->count() !== 1) {
            return null;
        }

        if ($invoice->installments->contains(
            fn (PaymentInstallment $row) => $row->isCancelled() || $row->hasRecordedPayment() || $row->isStripeCheckoutSettled()
        )) {
            return null;
        }

        if (self::hasPendingStripePayment($installment)) {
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

    /** True while an async Stripe payment (e.g. SEPA debit) is still processing for this installment's invoice. */
    public static function hasPendingStripePayment(PaymentInstallment $installment): bool
    {
        if ($installment->isCancelled() || $installment->status === PaymentInstallmentStatus::Paid) {
            return false;
        }

        $invoice = $installment->invoice;

        if ($invoice !== null) {
            if ($invoice->isCancelled()) {
                return false;
            }

            $invoice->loadMissing(['installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements']);
            $rows = $invoice->installments;
        } else {
            $installment->loadMissing(['stripeCheckoutSessions', 'stripeCheckoutSettlements']);
            $rows = collect([$installment]);
        }

        if ($rows->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled())) {
            return false;
        }

        $settledSessionIds = $rows
            ->flatMap(fn (PaymentInstallment $row) => $row->stripeCheckoutSettlements->pluck('session_id'))
            ->flip()
            ->all();

        foreach ($rows as $row) {
            foreach ($row->stripeCheckoutSessions as $session) {
                if ($session->processing_at !== null
                    && $session->failed_at === null
                    && $session->expired_at === null
                    && ! isset($settledSessionIds[$session->session_id])) {
                    return true;
                }
            }
        }

        return false;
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
     * Records a completed-but-unpaid Checkout Session (e.g. SEPA in-flight) as processing
     * and expires any other still-open Checkout Sessions on the same invoice.
     */
    public static function markStripeSessionProcessing(PaymentInstallment $installment, string $sessionId, ?int $amount = null): void
    {
        $otherOpenIds = DB::transaction(function () use ($installment, $sessionId, $amount): array {
            if ($installment->invoice_id !== null) {
                Invoice::query()->whereKey($installment->invoice_id)->lockForUpdate()->first();
            }

            $current = PaymentInstallment::query()->lockForUpdate()->find($installment->id);

            if ($current === null) {
                return [];
            }

            if (StripeCheckoutSettlement::query()->where('session_id', $sessionId)->exists()) {
                return [];
            }

            $existing = StripeCheckoutSession::query()
                ->where('session_id', $sessionId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->failed_at !== null) {
                    return [];
                }

                if ($existing->processing_at === null) {
                    $existing->update(['processing_at' => now()]);
                }
            } else {
                StripeCheckoutSession::query()->insertOrIgnore([
                    'tenant_id' => $current->tenant_id,
                    'session_id' => $sessionId,
                    'payment_installment_id' => $current->id,
                    'amount' => $amount ?? $current->amount,
                    'processing_at' => now(),
                    'created_at' => now(),
                ]);
            }

            $rowIds = $current->invoice_id !== null
                ? PaymentInstallment::query()->where('invoice_id', $current->invoice_id)->pluck('id')->all()
                : [$current->id];

            $settledIds = StripeCheckoutSettlement::query()
                ->whereIn('payment_installment_id', $rowIds)
                ->pluck('session_id')
                ->all();

            return StripeCheckoutSession::query()
                ->whereIn('payment_installment_id', $rowIds)
                ->where('session_id', '!=', $sessionId)
                ->whereNull('expired_at')
                ->whereNull('failed_at')
                ->whereNull('processing_at')
                ->when($settledIds !== [], fn ($q) => $q->whereNotIn('session_id', $settledIds))
                ->pluck('session_id')
                ->all();
        }, 3);

        if ($otherOpenIds === []) {
            return;
        }

        $secret = PaymentSettings::activeStripeSecretKey();

        if ($secret === null) {
            return;
        }

        $client = new StripeClient($secret);

        foreach ($otherOpenIds as $otherSessionId) {
            try {
                $other = $client->checkout->sessions->retrieve($otherSessionId);

                if ($other->status === 'open') {
                    $client->checkout->sessions->expire($otherSessionId);
                }

                if (in_array($other->status, ['open', 'expired'], true)) {
                    StripeCheckoutSession::query()
                        ->where('session_id', $otherSessionId)
                        ->whereNull('expired_at')
                        ->update(['expired_at' => now()]);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Records checkout.session.async_payment_failed on the session unless it already produced an applied settlement. */
    public static function markStripeSessionFailed(PaymentInstallment $installment, string $sessionId, ?int $amount = null): void
    {
        DB::transaction(function () use ($installment, $sessionId, $amount): void {
            if ($installment->invoice_id !== null) {
                Invoice::query()->whereKey($installment->invoice_id)->lockForUpdate()->first();
            }

            $current = PaymentInstallment::query()->lockForUpdate()->find($installment->id);

            if ($current === null) {
                return;
            }

            $alreadySettled = StripeCheckoutSettlement::query()
                ->where('session_id', $sessionId)
                ->where('applied', true)
                ->exists();

            if ($alreadySettled) {
                return;
            }

            $existing = StripeCheckoutSession::query()
                ->where('session_id', $sessionId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->failed_at === null) {
                    $existing->update(['failed_at' => now()]);
                }
            } else {
                StripeCheckoutSession::query()->insertOrIgnore([
                    'tenant_id' => $current->tenant_id,
                    'session_id' => $sessionId,
                    'payment_installment_id' => $current->id,
                    'amount' => $amount ?? $current->amount,
                    'failed_at' => now(),
                    'created_at' => now(),
                ]);
            }
        }, 3);
    }

    /**
     * Expires all open Stripe Checkout Sessions on the installment's invoice
     * before a manual booking commits. Refuses the manual booking if a Stripe
     * payment is already complete/processing or cannot be expired, while skipping
     * sessions that already failed asynchronously or were recorded as unapplied conflicts.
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

        $unappliedConflicts = array_fill_keys(
            StripeCheckoutSettlement::query()
                ->whereIn('payment_installment_id', $rowIds)
                ->where('applied', false)
                ->pluck('session_id')
                ->all(),
            true,
        );

        $sessionMap = [];

        foreach ($tracked as $sessionId => $record) {
            if ($record->expired_at !== null || $record->failed_at !== null || isset($unappliedConflicts[$sessionId])) {
                continue;
            }

            if ($record->processing_at !== null) {
                throw ValidationException::withMessages(['installment' => __('payments.manualBlockedByActiveStripe')]);
            }

            $sessionMap[$sessionId] = $record->payment_installment_id;
        }

        foreach ($rows as $row) {
            if ($row->stripe_checkout_session_id !== null
                && ! $tracked->has($row->stripe_checkout_session_id)
                && ! isset($unappliedConflicts[$row->stripe_checkout_session_id])) {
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
