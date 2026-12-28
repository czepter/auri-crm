<?php

namespace App\Payments\Actions;

use App\Crm\Actions\NotifyStudio;
use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\WorkflowEventType;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\Studio\StripePaymentConflict;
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
        ?int $expectedRemaining = null,
        bool $exactAmount = false,
    ): PaymentInstallment {
        $caseId = $installment->plan?->case_id ?? $installment->invoice?->case_id;

        $result = DB::transaction(function () use ($installment, $caseId, $method, $paidOn, $reference, $actor, $amount, $checkoutSessionId, $expectedRemaining, $exactAmount) {
            // IssueInvoice's order: project before rate, so audit/outbox FKs on cases cannot deadlock.
            if ($caseId !== null) {
                ClientCase::query()->whereKey($caseId)->lockForUpdate()->first();
            }

            $current = $installment->newQuery()->lockForUpdate()->find($installment->id);

            if ($current === null) {
                if ($checkoutSessionId === null) {
                    throw ValidationException::withMessages(['installment' => __('payments.cancelledNotPayable')]);
                }

                return ['recorded' => false, 'status' => null, 'conflict' => null];
            }

            if ($current->status === PaymentInstallmentStatus::Cancelled) {
                if ($checkoutSessionId === null) {
                    throw ValidationException::withMessages(['installment' => __('payments.cancelledNotPayable')]);
                }

                $recordedAmount = $amount ?? (int) $current->amount;
                $claimed = StripeCheckoutSettlement::query()->insertOrIgnore([
                    'tenant_id' => $current->tenant_id,
                    'session_id' => $checkoutSessionId,
                    'payment_installment_id' => $current->id,
                    'payment_intent_id' => $reference,
                    'amount' => $recordedAmount,
                    'applied' => false,
                    'created_at' => now(),
                ]);

                if ($claimed === 0) {
                    return ['recorded' => false, 'status' => $current->status, 'conflict' => null];
                }

                AuditLogger::record(
                    event: 'payment_installment.stripe_on_cancelled',
                    actor: null,
                    context: [
                        'session_id' => $checkoutSessionId,
                        'payment_intent' => $reference,
                        'amount' => $recordedAmount,
                    ],
                    subject: $current->public_id,
                    projectId: $current->case()?->id,
                );

                $this->reportCancelled($current, $recordedAmount, $checkoutSessionId, $reference);

                return [
                    'recorded' => false,
                    'status' => $current->status,
                    'conflict' => [
                        'kind' => 'cancelled',
                        'session_id' => $checkoutSessionId,
                        'payment_intent' => $reference,
                        'amount' => $recordedAmount,
                    ],
                ];
            }

            if ($checkoutSessionId === null && $expectedRemaining !== null && $current->remaining() !== $expectedRemaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.paymentChangedWithOpen', ['open' => DocumentMergeData::money($current->remaining())]),
                ]);
            }

            if ($checkoutSessionId !== null) {
                $incomingAmount = $amount ?? $current->remaining();

                if ($current->status === PaymentInstallmentStatus::Paid || $incomingAmount > $current->remaining()) {
                    $claimed = StripeCheckoutSettlement::query()->insertOrIgnore([
                        'tenant_id' => $current->tenant_id,
                        'session_id' => $checkoutSessionId,
                        'payment_installment_id' => $current->id,
                        'payment_intent_id' => $reference,
                        'amount' => $incomingAmount,
                        'applied' => false,
                        'created_at' => now(),
                    ]);

                    if ($claimed === 0) {
                        return ['recorded' => false, 'status' => $current->status, 'conflict' => null];
                    }

                    AuditLogger::record(
                        event: 'payment_installment.stripe_overpaid',
                        actor: null,
                        context: [
                            'session_id' => $checkoutSessionId,
                            'payment_intent' => $reference,
                            'amount' => $incomingAmount,
                            'remaining' => $current->remaining(),
                            'existing_method' => $current->settled_via?->value,
                            'existing_reference' => $current->payment_reference,
                        ],
                        subject: $current->public_id,
                        projectId: $current->case()?->id,
                    );

                    if ($method === SettledVia::Stripe) {
                        $this->reportOverpaid($current, $incomingAmount, $checkoutSessionId, $reference);
                    }

                    return [
                        'recorded' => false,
                        'status' => $current->status,
                        'conflict' => [
                            'kind' => $current->status === PaymentInstallmentStatus::Paid ? 'overpaid' : 'exceeds_remaining',
                            'session_id' => $checkoutSessionId,
                            'payment_intent' => $reference,
                            'amount' => $incomingAmount,
                        ],
                    ];
                }
            }

            if ($current->status === PaymentInstallmentStatus::Paid) {
                if ($amount === null) {
                    return ['recorded' => false, 'status' => $current->status, 'conflict' => null];
                }

                if ($exactAmount && $amount !== $current->remaining()) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.amountMismatch', ['expected' => DocumentMergeData::money($current->remaining())]),
                    ]);
                }

                if ($amount > $current->remaining()) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.amountExceedsRemaining', ['open' => DocumentMergeData::money($current->remaining())]),
                    ]);
                }

                return ['recorded' => false, 'status' => $current->status, 'conflict' => null];
            }

            if ($checkoutSessionId !== null) {
                $claimed = StripeCheckoutSettlement::query()->insertOrIgnore([
                    'tenant_id' => $current->tenant_id,
                    'session_id' => $checkoutSessionId,
                    'payment_installment_id' => $current->id,
                    'payment_intent_id' => $reference,
                    'amount' => $amount ?? $current->remaining(),
                    'applied' => true,
                    'created_at' => now(),
                ]);

                if ($claimed === 0) {
                    return ['recorded' => false, 'status' => $current->status, 'conflict' => null];
                }
            }

            // For non-session calls (manual / legacy), guard against another payment arriving between load and lock.
            if ($checkoutSessionId === null && (int) $current->paid_amount !== (int) $installment->paid_amount) {
                throw ValidationException::withMessages(['amount' => __('payments.paymentChanged')]);
            }

            $booked = $amount ?? $current->remaining();

            if ($checkoutSessionId === null) {
                if (trim($paidOn) === '') {
                    throw ValidationException::withMessages(['paid_on' => __('validation.required', ['attribute' => __('payments.paidOn')])]);
                }

                if ($booked < 1) {
                    throw ValidationException::withMessages(['amount' => __('payments.paidAmountRequired')]);
                }

                if ($exactAmount && $amount !== null && $amount !== $current->remaining()) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.amountMismatch', ['expected' => DocumentMergeData::money($current->remaining())]),
                    ]);
                }

                if ($booked > $current->remaining()) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.amountExceedsRemaining', ['open' => DocumentMergeData::money($current->remaining())]),
                    ]);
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

            return ['recorded' => true, 'status' => $status, 'conflict' => null];
        }, 3);

        $installment = $installment->fresh();

        if ($result['conflict'] !== null) {
            app(NotifyStudio::class)(new StripePaymentConflict(
                $installment,
                $result['conflict']['kind'],
                $result['conflict']['session_id'],
                $result['conflict']['payment_intent'],
                $result['conflict']['amount'],
            ));
        }

        if ($result['recorded'] && $result['status'] === PaymentInstallmentStatus::Paid && ! $installment->invoice?->isImported()) {
            InstallmentPaid::dispatch($installment);
        }

        return $installment;
    }

    private function reportCancelled(PaymentInstallment $installment, ?int $amount, string $sessionId, ?string $reference): void
    {
        report(new RuntimeException(sprintf(
            'Zahlung für stornierte Rate %s eingegangen (Session %s, Intent %s, Betrag %s).',
            $installment->public_id,
            $sessionId,
            $reference ?? '-',
            $amount ?? $installment->remaining(),
        )));
    }

    private function reportOverpaid(PaymentInstallment $installment, ?int $amount, string $sessionId, ?string $reference): void
    {
        report(new RuntimeException(sprintf(
            'Stripe-Zahlung für bereits bezahlte Rate %s eingegangen (Session %s, Intent %s, Betrag %s).',
            $installment->public_id,
            $sessionId,
            $reference ?? '-',
            $amount ?? $installment->remaining(),
        )));
    }
}
