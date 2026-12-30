<?php

namespace App\Payments\Support;

use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\StripeClient;
use Throwable;

/**
 * AURIC-810: one payment path per invoice — either Stripe for the full unpaid
 * invoice amount, or manual payment(s), never mixed on the same invoice.
 */
final class InvoicePaymentRule
{
    // Stripe Checkout Sessions expire at most 24 hours after creation (+1h skew buffer).
    private const STRIPE_SESSION_MAX_AGE_HOURS = 25;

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
     * Read-only escalation guard mirroring expireOpenStripeSessions(): blocks
     * "Anrufen" while an async SEPA payment is processing, a Checkout Session is
     * still open or paid without webhook, or an uncheckable session is within
     * the 25h window. Never mutates sessions or installment state.
     */
    public static function hasBlockingStripeSessionForEscalation(PaymentInstallment $installment): bool
    {
        if (self::hasPendingStripePayment($installment)) {
            return true;
        }

        $invoice = $installment->invoice;
        $rows = $invoice !== null
            ? $invoice->installments()->get()
            : collect([$installment]);

        $rowIds = $rows->pluck('id')->all();

        $tracked = StripeCheckoutSession::query()
            ->whereIn('payment_installment_id', $rowIds)
            ->get()
            ->keyBy('session_id');

        $settledIds = array_fill_keys(
            StripeCheckoutSettlement::query()
                ->whereIn('payment_installment_id', $rowIds)
                ->pluck('session_id')
                ->all(),
            true,
        );

        /** @var array<string, ?CarbonInterface> $sessionMap */
        $sessionMap = [];

        foreach ($tracked as $sessionId => $record) {
            if ($record->expired_at !== null || $record->failed_at !== null || isset($settledIds[$sessionId])) {
                continue;
            }

            if ($record->processing_at !== null) {
                return true;
            }

            $sessionMap[$sessionId] = $record->created_at;
        }

        foreach ($rows as $row) {
            if ($row->stripe_checkout_session_id !== null
                && ! $tracked->has($row->stripe_checkout_session_id)
                && ! isset($settledIds[$row->stripe_checkout_session_id])) {
                $sessionMap[$row->stripe_checkout_session_id] = $row->updated_at ?? $row->created_at;
            }
        }

        if ($sessionMap === []) {
            return false;
        }

        $stripeEnabled = (bool) StudioSettings::current()->payments_stripe_enabled;
        $activeSecret = PaymentSettings::activeStripeSecretKey();
        $liveSecret = PaymentSettings::liveStripeSecretKey();
        $activeClient = $activeSecret === null ? null : new StripeClient($activeSecret);
        $liveIsLive = $liveSecret !== null && (str_starts_with($liveSecret, 'sk_live_') || str_starts_with($liveSecret, 'rk_live_'));
        $liveClient = ! $liveIsLive ? null : ($liveSecret === $activeSecret ? $activeClient : new StripeClient($liveSecret));
        $activeIsLive = $activeSecret !== null && (str_starts_with($activeSecret, 'sk_live_') || str_starts_with($activeSecret, 'rk_live_'));

        foreach ($sessionMap as $sessionId => $createdAt) {
            $isTestSession = str_starts_with($sessionId, 'cs_test_');
            $isLiveSession = str_starts_with($sessionId, 'cs_live_');
            $isStale = $createdAt !== null && $createdAt->lte(now()->subHours(self::STRIPE_SESSION_MAX_AGE_HOURS));

            if ($activeIsLive && $isTestSession) {
                continue;
            }

            $client = $isLiveSession ? $liveClient : $activeClient;

            if ($client === null) {
                if (! $isStale) {
                    return true;
                }

                continue;
            }

            try {
                $session = $client->checkout->sessions->retrieve($sessionId);
            } catch (InvalidRequestException $e) {
                $missing = $e->getHttpStatus() === 404 || $e->getStripeCode() === 'resource_missing';

                if ($missing && ($isTestSession || $isStale)) {
                    continue;
                }

                report($e);

                return true;
            } catch (AuthenticationException|PermissionException $e) {
                if ($isStale) {
                    continue;
                }

                report($e);

                return true;
            } catch (Throwable $e) {
                if (! $stripeEnabled && $isStale) {
                    continue;
                }

                report($e);

                return true;
            }

            if ($session->status !== 'expired') {
                return true;
            }
        }

        return false;
    }

    /**
     * Expires all open Stripe Checkout Sessions on the installment's invoice
     * before a manual booking, cancellation, or plan settlement commits. Refuses
     * when a Stripe payment is already complete/processing or a still-live session
     * cannot be expired, while letting past-24h sessions expire locally when
     * Stripe was disabled, switched accounts, or moved from test to live mode.
     */
    public static function expireOpenStripeSessions(PaymentInstallment $installment, string $errorKey = 'installment'): void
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

        /** @var array<string, array{installment_id: int, created_at: ?CarbonInterface}> $sessionMap */
        $sessionMap = [];

        foreach ($tracked as $sessionId => $record) {
            if ($record->expired_at !== null || $record->failed_at !== null || isset($unappliedConflicts[$sessionId])) {
                continue;
            }

            if ($record->processing_at !== null) {
                throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByActiveStripe')]);
            }

            $sessionMap[$sessionId] = [
                'installment_id' => $record->payment_installment_id,
                'created_at' => $record->created_at,
            ];
        }

        foreach ($rows as $row) {
            if ($row->stripe_checkout_session_id !== null
                && ! $tracked->has($row->stripe_checkout_session_id)
                && ! isset($unappliedConflicts[$row->stripe_checkout_session_id])) {
                $sessionMap[$row->stripe_checkout_session_id] = [
                    'installment_id' => $row->id,
                    'created_at' => $row->updated_at ?? $row->created_at,
                ];
            }
        }

        if ($sessionMap === []) {
            return;
        }

        $stripeEnabled = (bool) StudioSettings::current()->payments_stripe_enabled;
        $activeSecret = PaymentSettings::activeStripeSecretKey();
        $liveSecret = PaymentSettings::liveStripeSecretKey();
        $activeClient = $activeSecret === null ? null : new StripeClient($activeSecret);
        $liveIsLive = $liveSecret !== null && (str_starts_with($liveSecret, 'sk_live_') || str_starts_with($liveSecret, 'rk_live_'));
        $liveClient = ! $liveIsLive ? null : ($liveSecret === $activeSecret ? $activeClient : new StripeClient($liveSecret));
        $activeIsLive = $activeSecret !== null && (str_starts_with($activeSecret, 'sk_live_') || str_starts_with($activeSecret, 'rk_live_'));

        foreach ($sessionMap as $sessionId => $meta) {
            $isTestSession = str_starts_with($sessionId, 'cs_test_');
            $isLiveSession = str_starts_with($sessionId, 'cs_live_');
            $isStale = $meta['created_at'] !== null && $meta['created_at']->lte(now()->subHours(self::STRIPE_SESSION_MAX_AGE_HOURS));

            if ($activeIsLive && $isTestSession) {
                self::recordExpiredSession($tracked->get($sessionId), $installment, $sessionId, $meta['installment_id']);

                continue;
            }

            $client = $isLiveSession ? $liveClient : $activeClient;

            if ($client === null) {
                if (! $isStale) {
                    throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByStripeExpireFailed')]);
                }

                self::recordExpiredSession($tracked->get($sessionId), $installment, $sessionId, $meta['installment_id']);

                continue;
            }

            try {
                $session = $client->checkout->sessions->retrieve($sessionId);
            } catch (InvalidRequestException $e) {
                $missing = $e->getHttpStatus() === 404 || $e->getStripeCode() === 'resource_missing';

                if ($missing && (str_starts_with($sessionId, 'cs_test_') || $isStale)) {
                    self::recordExpiredSession($tracked->get($sessionId), $installment, $sessionId, $meta['installment_id']);

                    continue;
                }

                report($e);

                throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByStripeExpireFailed')]);
            } catch (AuthenticationException|PermissionException $e) {
                if ($isStale) {
                    self::recordExpiredSession($tracked->get($sessionId), $installment, $sessionId, $meta['installment_id']);

                    continue;
                }

                report($e);

                throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByStripeExpireFailed')]);
            } catch (Throwable $e) {
                if (! $stripeEnabled && $isStale) {
                    self::recordExpiredSession($tracked->get($sessionId), $installment, $sessionId, $meta['installment_id']);

                    continue;
                }

                report($e);

                throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByStripeExpireFailed')]);
            }

            if ($session->status === 'complete') {
                throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByActiveStripe')]);
            }

            if ($session->status === 'open') {
                try {
                    $client->checkout->sessions->expire($sessionId);
                } catch (Throwable $e) {
                    report($e);

                    throw ValidationException::withMessages([$errorKey => __('payments.manualBlockedByStripeExpireFailed')]);
                }
            }

            self::recordExpiredSession($tracked->get($sessionId), $installment, $sessionId, $meta['installment_id']);
        }
    }

    private static function recordExpiredSession(
        ?StripeCheckoutSession $existing,
        PaymentInstallment $installment,
        string $sessionId,
        int $installmentId,
    ): void {
        if ($existing !== null) {
            $existing->update(['expired_at' => now()]);

            return;
        }

        StripeCheckoutSession::query()->insertOrIgnore([
            'tenant_id' => $installment->tenant_id,
            'session_id' => $sessionId,
            'payment_installment_id' => $installmentId,
            'amount' => $installment->amount,
            'expired_at' => now(),
            'created_at' => now(),
        ]);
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
