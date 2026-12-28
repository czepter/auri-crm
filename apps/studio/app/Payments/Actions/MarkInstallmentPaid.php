<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Enums\WorkflowEventType;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The only writer of an installment's settlement — status, settled_via,
 * paid_on and payment_reference together, in one write, because a status
 * of `paid` with no record of how it happened is exactly the "chosen in
 * advance" shape T-07's issue rules out. Called with a real transfer or
 * manual receipt today; the same action, unchanged, is the one a future
 * Stripe webhook (M-04/M-05) is expected to call with SettledVia::Stripe.
 *
 * Idempotency guards the row, not the trigger: an
 * installment already marked paid is returned as-is, with no second write
 * and no second InstallmentPaid dispatch, so two staff submissions (or one
 * retried request) racing for the same installment produce exactly one
 * event.
 *
 * #414: a transfer that comes up short books as far as it goes. Amounts add
 * up across calls, so the caller passes what arrived and never a running
 * total. InstallmentPaid fires only once the row is fully settled.
 */
class MarkInstallmentPaid
{
    public function __invoke(
        PaymentInstallment $installment,
        SettledVia $method,
        string $paidOn,
        ?string $reference,
        ?User $actor = null,
        ?int $amount = null,
        ?string $checkoutSessionId = null,
    ): PaymentInstallment {
        $caseId = $installment->plan?->case_id ?? $installment->invoice?->case_id;

        $result = DB::transaction(function () use ($installment, $caseId, $method, $paidOn, $reference, $actor, $amount, $checkoutSessionId) {
            // IssueInvoice's order: project before rate, so audit/outbox FKs on cases cannot deadlock.
            if ($caseId !== null) {
                ClientCase::query()->whereKey($caseId)->lockForUpdate()->first();
            }

            $current = $installment->newQuery()->lockForUpdate()->find($installment->id);

            if ($current === null) {
                if ($method !== SettledVia::Stripe) {
                    throw ValidationException::withMessages(['installment' => __('payments.cancelledNotPayable')]);
                }

                return ['recorded' => false, 'status' => null];
            }

            if ($current->status === PaymentInstallmentStatus::Cancelled) {
                $this->reportCancelled($current, $amount);

                if ($method !== SettledVia::Stripe) {
                    throw ValidationException::withMessages(['installment' => __('payments.cancelledNotPayable')]);
                }

                return ['recorded' => false, 'status' => $current->status];
            }

            if ($checkoutSessionId !== null) {
                $claimed = StripeCheckoutSettlement::query()->insertOrIgnore([
                    'tenant_id' => $current->tenant_id,
                    'session_id' => $checkoutSessionId,
                    'payment_installment_id' => $current->id,
                    'created_at' => now(),
                ]);

                if ($claimed === 0) {
                    return ['recorded' => false, 'status' => $current->status];
                }
            }

            if ($current->status === PaymentInstallmentStatus::Paid) {
                if ($method === SettledVia::Stripe && $checkoutSessionId !== null) {
                    $this->reportOverpaid($current, $amount, $checkoutSessionId);
                }

                return ['recorded' => false, 'status' => $current->status];
            }

            // For non-session calls (manual / legacy), guard against another payment arriving between load and lock.
            if ($checkoutSessionId === null && (int) $current->paid_amount !== (int) $installment->paid_amount) {
                if ($method !== SettledVia::Stripe) {
                    throw ValidationException::withMessages(['amount' => __('payments.paymentChanged')]);
                }

                return ['recorded' => false, 'status' => $current->status];
            }

            $booked = $amount ?? $current->remaining();

            if ($method !== SettledVia::Stripe) {
                if (trim($paidOn) === '') {
                    throw ValidationException::withMessages(['paid_on' => __('validation.required', ['attribute' => __('payments.paidOn')])]);
                }

                if ($booked < 1) {
                    throw ValidationException::withMessages(['amount' => __('payments.paidAmountRequired')]);
                }
            }

            $paidAmount = (int) $current->paid_amount + $booked;
            $status = $paidAmount >= (int) $current->amount
                ? PaymentInstallmentStatus::Paid
                : PaymentInstallmentStatus::Partial;

            $current->update([
                'status' => $status,
                'settled_via' => $method,
                'paid_on' => $paidOn,
                'payment_reference' => $reference,
                'paid_amount' => $paidAmount,
            ]);

            AuditLogger::record(
                event: 'payment_installment.paid',
                actor: $actor,
                context: [
                    'number' => $current->invoice?->number,
                    'method' => $method->value,
                    'paid_on' => $paidOn,
                    'reference' => $reference,
                    'amount' => $booked,
                    'remaining' => max(0, (int) $current->amount - $paidAmount),
                ],
                subject: $current->public_id,
                projectId: $current->case()?->id,
            );

            if ($status === PaymentInstallmentStatus::Paid && ! $current->invoice?->isImported() && $current->case() !== null) {
                WorkflowEvent::record(WorkflowEventType::PaymentReceived, $current->case()->id, ['installment' => $current->public_id]);
            }

            return ['recorded' => true, 'status' => $status];
        }, 3);

        $installment = $installment->fresh();

        if ($result['recorded'] && $result['status'] === PaymentInstallmentStatus::Paid && ! $installment->invoice?->isImported()) {
            InstallmentPaid::dispatch($installment);
        }

        return $installment;
    }

    private function reportCancelled(PaymentInstallment $installment, ?int $amount): void
    {
        report(new RuntimeException(sprintf(
            'Zahlung für stornierte Rate %s eingegangen (Session %s, Betrag %s).',
            $installment->public_id,
            $installment->stripe_checkout_session_id ?? '-',
            $amount ?? $installment->remaining(),
        )));
    }

    private function reportOverpaid(PaymentInstallment $installment, ?int $amount, string $sessionId): void
    {
        report(new RuntimeException(sprintf(
            'Stripe-Zahlung für bereits bezahlte Rate %s eingegangen (Session %s, Betrag %s).',
            $installment->public_id,
            $sessionId,
            $amount ?? $installment->remaining(),
        )));
    }
}
