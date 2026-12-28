<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Support\InvoicePaymentRule;
use App\Payments\Support\PaymentSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
        $client = new StripeClient(PaymentSettings::activeStripeSecretKey());

        [$locked, $payable] = $this->lockAndAuthorize($installment);

        if ($locked->stripe_checkout_session_id !== null) {
            StripeCheckoutSession::query()->insertOrIgnore([
                'tenant_id' => $locked->tenant_id,
                'session_id' => $locked->stripe_checkout_session_id,
                'payment_installment_id' => $locked->id,
                'amount' => $locked->amount,
                'created_at' => now(),
            ]);

            $existing = $client->checkout->sessions->retrieve($locked->stripe_checkout_session_id);

            if ($existing->status === 'open' && $existing->amount_total === $payable) {
                return $existing->url;
            }
        }

        $previous = $locked->stripe_checkout_session_id;
        $idempotencyKey = $previous === null
            ? "{$locked->public_id}:{$payable}"
            : "{$locked->public_id}:{$payable}:{$previous}";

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
                ->with(['plan', 'invoice.installments.stripeCheckoutSettlements', 'invoice.creditNotes', 'stripeCheckoutSettlements'])
                ->lockForUpdate()
                ->find($installment->id);

            if ($current === null) {
                throw ValidationException::withMessages(['installment' => __('payments.stripeNotAllowed')]);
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
