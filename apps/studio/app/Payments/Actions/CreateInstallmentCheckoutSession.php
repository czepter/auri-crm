<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\InvoicePaymentRule;
use App\Payments\Support\PaymentSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;
use Throwable;

/**
 * The one place a Stripe object is ever created — never eagerly, only from
 * the client's own "Jetzt zahlen" click (T-07's amendment to this story:
 * "nothing is created in Stripe until the client clicks pay"). Called by
 * App\Portal\Http\Controllers\PaymentCheckoutController, never from a queued
 * job or a plan lifecycle hook.
 *
 * A Checkout Session, not an Invoice or a bare PaymentIntent. The acceptance
 * this button needs is "redirect the client to Stripe's hosted payment
 * page", which is exactly what a Checkout Session's `url` gives for free. An
 * Invoice is Stripe's own primitive for invoicing-and-waiting — a due date
 * and Stripe-hosted dunning, never a client-present redirect — which is the
 * opposite of a click-to-pay button, and T-07's own issue already flagged
 * the original "one invoice per installment" phrasing for revisiting here. A
 * bare PaymentIntent has no hosted page of its own; using one would mean
 * building and maintaining a Stripe Elements card form on this screen
 * instead of the one redirect a Checkout Session already provides.
 *
 * Idempotent twice over. The installment's own stripe_checkout_session_id
 * column is what a repeat click actually reuses — checked first, before any
 * Stripe call. Stripe's own idempotency key (the installment's public_id and
 * the payable, which #414's part payments move under it) only guards the
 * narrower case of two requests racing
 * before that column is written; unlike the column, it expires after 24
 * hours on Stripe's side, so it is a second line of defence, not the first.
 */
class CreateInstallmentCheckoutSession
{
    public function __invoke(PaymentInstallment $installment, string $successUrl, string $cancelUrl): string
    {
        $activeSecret = PaymentSettings::activeStripeSecretKey();

        if ($activeSecret === null) {
            throw ValidationException::withMessages(['installment' => __('payments.stripeCheckoutUnavailable')]);
        }

        $client = new StripeClient($activeSecret);
        $activeIsLive = str_starts_with($activeSecret, 'sk_live_') || str_starts_with($activeSecret, 'rk_live_');
        $liveSecret = PaymentSettings::liveStripeSecretKey();
        $liveIsLive = $liveSecret !== null && (str_starts_with($liveSecret, 'sk_live_') || str_starts_with($liveSecret, 'rk_live_'));
        $liveClient = ! $liveIsLive ? null : ($liveSecret === $activeSecret ? $client : new StripeClient($liveSecret));

        [$locked, $payable] = $this->lockAndAuthorize($installment);

        $rowIds = $locked->invoice !== null
            ? $locked->invoice->installments->pluck('id')->all()
            : [$locked->id];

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

        $candidateIds = [];

        foreach ($tracked as $sessionId => $record) {
            if ($record->expired_at === null && $record->failed_at === null && ! isset($settledIds[$sessionId])) {
                $candidateIds[$sessionId] = $record->created_at;
            }
        }

        if ($locked->stripe_checkout_session_id !== null
            && ! $tracked->has($locked->stripe_checkout_session_id)
            && ! isset($settledIds[$locked->stripe_checkout_session_id])) {
            StripeCheckoutSession::query()->insertOrIgnore([
                'tenant_id' => $locked->tenant_id,
                'session_id' => $locked->stripe_checkout_session_id,
                'payment_installment_id' => $locked->id,
                'amount' => $locked->amount,
                'created_at' => now(),
            ]);
            $candidateIds[$locked->stripe_checkout_session_id] = $locked->updated_at ?? $locked->created_at;
        }

        $reusableUrl = null;

        foreach ($candidateIds as $sessionId => $createdAt) {
            $isTestSession = str_starts_with($sessionId, 'cs_test_');
            $isLiveSession = str_starts_with($sessionId, 'cs_live_');

            if ($activeIsLive && $isTestSession) {
                StripeCheckoutSession::query()
                    ->where('session_id', $sessionId)
                    ->whereNull('expired_at')
                    ->update(['expired_at' => now()]);

                continue;
            }

            $retrieveClient = $isLiveSession ? $liveClient : $client;

            if ($retrieveClient === null) {
                $isStale = $createdAt !== null && $createdAt->lte(now()->subHours(25));

                if ($isStale) {
                    StripeCheckoutSession::query()
                        ->where('session_id', $sessionId)
                        ->whereNull('expired_at')
                        ->update(['expired_at' => now()]);

                    continue;
                }

                throw ValidationException::withMessages(['installment' => __('payments.stripeProcessing')]);
            }

            try {
                $existing = $retrieveClient->checkout->sessions->retrieve($sessionId);
            } catch (InvalidRequestException $e) {
                $missing = $e->getHttpStatus() === 404 || $e->getStripeCode() === 'resource_missing';

                if ($missing && $isTestSession) {
                    StripeCheckoutSession::query()
                        ->where('session_id', $sessionId)
                        ->whereNull('expired_at')
                        ->update(['expired_at' => now()]);

                    continue;
                }

                report($e);

                throw ValidationException::withMessages(['installment' => __('payments.stripeCheckoutUnavailable')]);
            } catch (ApiErrorException $e) {
                report($e);

                throw ValidationException::withMessages(['installment' => __('payments.stripeCheckoutUnavailable')]);
            }

            if ($existing->status === 'complete') {
                if ($existing->payment_status !== 'paid') {
                    InvoicePaymentRule::markStripeSessionProcessing($locked, $sessionId, $existing->amount_total);
                }

                throw ValidationException::withMessages(['installment' => __('payments.stripeProcessing')]);
            }

            if ($existing->status === 'expired') {
                StripeCheckoutSession::query()
                    ->where('session_id', $sessionId)
                    ->whereNull('expired_at')
                    ->update(['expired_at' => now()]);

                continue;
            }

            if ($existing->status === 'open') {
                if (! $activeIsLive && $isLiveSession) {
                    throw ValidationException::withMessages(['installment' => __('payments.stripeProcessing')]);
                }

                if ($sessionId === $locked->stripe_checkout_session_id
                    && $existing->amount_total === $payable) {
                    $reusableUrl = $existing->url;
                }
            }
        }

        if ($reusableUrl !== null) {
            return $reusableUrl;
        }

        $previous = $locked->stripe_checkout_session_id;
        $idempotencyKey = $previous === null
            ? "{$locked->public_id}:{$payable}"
            : "{$locked->public_id}:{$payable}:{$previous}";

        try {
            $session = $client->checkout->sessions->create([
                'mode' => 'payment',
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $payable,
                        'product_data' => ['name' => $this->description($locked)],
                    ],
                    'quantity' => 1,
                ]],
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ], [
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (ApiErrorException $e) {
            report($e);

            throw ValidationException::withMessages(['installment' => __('payments.stripeCheckoutUnavailable')]);
        }

        try {
            DB::transaction(function () use ($installment, $session, $payable): void {
                [$current] = $this->lockAndAuthorize($installment);

                $current->update(['stripe_checkout_session_id' => $session->id]);

                StripeCheckoutSession::query()->insertOrIgnore([
                    'tenant_id' => $current->tenant_id,
                    'session_id' => $session->id,
                    'payment_installment_id' => $current->id,
                    'amount' => $payable,
                    'created_at' => now(),
                ]);
            }, 3);
        } catch (ValidationException $e) {
            try {
                $client->checkout->sessions->expire($session->id);
            } catch (Throwable $expireError) {
                report($expireError);
            }

            throw $e;
        }

        return $session->url;
    }

    /** @return array{0: PaymentInstallment, 1: int} */
    private function lockAndAuthorize(PaymentInstallment $installment): array
    {
        return DB::transaction(function () use ($installment): array {
            $caseId = $installment->plan?->case_id ?? $installment->invoice?->case_id;

            if ($caseId !== null) {
                ClientCase::query()->whereKey($caseId)->lockForUpdate()->first();
            }

            if ($installment->invoice_id !== null) {
                Invoice::query()->whereKey($installment->invoice_id)->lockForUpdate()->first();
            }

            $current = PaymentInstallment::query()
                ->with(['plan', 'invoice.installments.stripeCheckoutSettlements', 'invoice.installments.stripeCheckoutSessions', 'invoice.creditNotes', 'stripeCheckoutSettlements', 'stripeCheckoutSessions'])
                ->lockForUpdate()
                ->find($installment->id);

            if ($current === null) {
                throw ValidationException::withMessages(['installment' => __('payments.stripeNotAllowed')]);
            }

            if (InvoicePaymentRule::hasPendingStripePayment($current)) {
                throw ValidationException::withMessages(['installment' => __('payments.stripeProcessing')]);
            }

            if ($current->invoice !== null) {
                $payable = InvoicePaymentRule::stripePayableAmount($current);

                if ($payable === null) {
                    throw ValidationException::withMessages(['installment' => __('payments.stripeNotAllowed')]);
                }

                return [$current, $payable];
            }

            if ($current->isCancelled()
                || $current->plan === null
                || $current->plan->isSettled()
                || $current->hasRecordedPayment()
                || $current->isStripeCheckoutSettled()
                || $current->remaining() <= 0) {
                throw ValidationException::withMessages(['installment' => __('payments.stripeNotAllowed')]);
            }

            return [$current, $current->remaining()];
        }, 3);
    }

    /** T-04's own allocated document number, when the plan has one — the same Verwendungszweck "Überweisen" already prints. */
    private function description(PaymentInstallment $installment): string
    {
        $reference = $installment->plan->reference;

        return $reference === null ? 'Zahlung' : "Zahlung {$reference}";
    }
}
