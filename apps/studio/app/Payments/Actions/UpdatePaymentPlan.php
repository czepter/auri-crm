<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of an existing plan's total and installments, past
 * CreatePaymentPlan's first write.
 *
 * Matched by public_id rather than replaced wholesale: an issued installment
 * carries its number, its PDF and its payment, and a delete-and-recreate
 * would drop all three (#407). A row the payload does not name is planning
 * and goes; an issued one cannot go at all, only be stornoed (#408).
 *
 * An issued row takes only its due_on and position from the payload — the
 * amount and title are refused by PaymentInstallment itself.
 *
 * One transaction around the total update and the row writes — required, not
 * just tidy, because the deferred constraint trigger on payment_installments
 * (2026_08_09_002500) checks at COMMIT, and a total written ahead of the rows
 * that match it would already violate "installments sum to total".
 */
class UpdatePaymentPlan
{
    /** @param  list<array{public_id?: ?string, amount: int, due_on: string, status?: string, paid_on?: ?string}>  $installments */
    public function __invoke(PaymentPlan $plan, int $total, array $installments): PaymentPlan
    {
        DB::transaction(function () use ($plan, $total, $installments) {
            // IssueInvoice's order: the project, then its quotes by id.
            ClientCase::query()->whereKey($plan->case_id)->lockForUpdate()->first();
            Quote::query()->where('case_id', $plan->case_id)->orderBy('id')->lockForUpdate()->get();
            $locked = PaymentPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $locked->setRelation('installments', $locked->installments()->lockForUpdate()->get());

            // #418: here rather than in the controller, so no second caller can
            // edit a plan that was settled.
            if ($locked->isSettled()) {
                throw ValidationException::withMessages(['installments' => __('payments.settleAlreadySettled')]);
            }

            // Pulled, not read: what stays behind once the payload is walked
            // is exactly the set of rows it no longer names.
            $existing = $locked->installments->keyBy('public_id');
            $this->refuse($locked, $existing, $installments);

            $quoteIds = $existing->reject->isCancelled()->pluck('quote_id')->unique();
            $sharedQuoteId = $quoteIds->count() === 1 ? $quoteIds->first() : null;

            $plan->update(['total' => $total]);

            foreach (array_values($installments) as $index => $payload) {
                $row = $existing->pull($payload['public_id'] ?? '');

                if ($row === null) {
                    $installment = $plan->installments()->create([
                        'amount' => $payload['amount'],
                        'due_on' => $payload['due_on'],
                        'status' => $payload['status'] ?? PaymentInstallmentStatus::Scheduled->value,
                        'sort_order' => $index,
                        'quote_id' => $sharedQuoteId,
                        ...(($payload['status'] ?? null) === PaymentInstallmentStatus::Paid->value
                            ? ['paid_amount' => $payload['amount'], 'paid_on' => $payload['paid_on'] ?? null]
                            : []),
                    ]);

                    WorkflowEvent::record(WorkflowEventType::InstallmentCreated, $plan->case_id, ['installment' => $installment->public_id]);

                    continue;
                }

                $row->update($row->isInvoiced()
                    ? ['due_on' => $payload['due_on'], 'sort_order' => $index]
                    : [
                        'amount' => $payload['amount'],
                        'due_on' => $payload['due_on'],
                        'status' => $row->status === PaymentInstallmentStatus::Partial
                            ? $row->status->value
                            : ($payload['status'] ?? $row->status->value),
                        'sort_order' => $index,
                        ...$this->mark($row, $payload),
                    ]);
            }

            $existing->each(function (PaymentInstallment $row) {
                abort_if($row->isInvoiced(), 422, 'An issued installment cannot be removed from the plan.');

                $row->delete();
            });

            AuditLogger::record(
                event: 'payment_plan.updated',
                actor: auth('staff')->user(),
                context: ['total' => $total, 'installments' => count($installments)],
                subject: $plan->public_id,
                projectId: $plan->case_id,
            );
        });

        return $plan->fresh('installments');
    }

    /**
     * Amount and date of a tick in the plan. settled_via stays empty, which
     * keeps it apart from a payment that was recorded or came through Stripe.
     * A rate ticked before these were written gets neither after the fact.
     * The date is the caller's: without one it stays empty, never today.
     *
     * @param  array{amount: int, status?: ?string, paid_on?: ?string}  $payload
     * @return array{paid_amount?: int, paid_on?: ?string}
     */
    private function mark(PaymentInstallment $row, array $payload): array
    {
        if ($row->status === PaymentInstallmentStatus::Partial || $row->settled_via !== null) {
            return [];
        }

        $paid = ($payload['status'] ?? $row->status->value) === PaymentInstallmentStatus::Paid->value;

        return match (true) {
            ! $paid => $row->status === PaymentInstallmentStatus::Paid ? ['paid_amount' => 0, 'paid_on' => null] : [],
            $row->status !== PaymentInstallmentStatus::Paid => ['paid_amount' => $payload['amount'], 'paid_on' => $payload['paid_on'] ?? null],
            $row->paid_on !== null => ['paid_amount' => $payload['amount']],
            default => [],
        };
    }

    /**
     * @param  Collection<string, PaymentInstallment>  $existing
     * @param  list<array{public_id?: ?string, status?: ?string, paid_on?: ?string}>  $installments
     */
    private function refuse(PaymentPlan $plan, Collection $existing, array $installments): void
    {
        $seen = [];
        foreach (array_values($installments) as $index => $item) {
            $id = $item['public_id'] ?? null;

            if (! is_string($id) || $id === '') {
                continue;
            }

            if (isset($seen[$id])) {
                throw ValidationException::withMessages([
                    "installments.{$index}.public_id" => __('validation.distinct', ['attribute' => "installments.{$index}.public_id"]),
                ]);
            }

            $seen[$id] = true;
        }

        $payload = collect($installments)->keyBy(fn (array $row) => $row['public_id'] ?? '');

        $adds = collect($installments)->contains(fn (array $row) => ! $existing->has($row['public_id'] ?? ''));

        if ($adds && ! $plan->takesNewRates()) {
            throw ValidationException::withMessages(['installments' => __('payments.newRateNeedsQuote')]);
        }

        $losesPayment = $existing->contains(function (PaymentInstallment $row) use ($payload) {
            if (! $row->hasRecordedPayment() || $row->isInvoiced() || ($row->status === PaymentInstallmentStatus::Paid && $row->settled_via === null)) {
                return false;
            }

            $kept = $payload->get($row->public_id);

            return $kept === null
                || ($row->status === PaymentInstallmentStatus::Paid && ($kept['status'] ?? null) === PaymentInstallmentStatus::Scheduled->value);
        });

        if ($losesPayment) {
            throw ValidationException::withMessages(['installments' => __('payments.paidRateKept')]);
        }

        foreach (array_values($installments) as $index => $item) {
            if (($item['status'] ?? null) !== PaymentInstallmentStatus::Paid->value) {
                continue;
            }

            $row = $existing->get($item['public_id'] ?? '');

            if (! filled($item['paid_on'] ?? null) && ($row === null || $row->status !== PaymentInstallmentStatus::Paid)) {
                throw ValidationException::withMessages([
                    "installments.{$index}.paid_on" => __('validation.required', ['attribute' => __('payments.paidOn')]),
                ]);
            }

            if (($row === null || $row->status !== PaymentInstallmentStatus::Paid) && (int) ($item['amount'] ?? 0) < 1) {
                throw ValidationException::withMessages([
                    "installments.{$index}.amount" => __('payments.paidAmountRequired'),
                ]);
            }

            if ($row !== null && $row->isInvoiced() && $row->status !== PaymentInstallmentStatus::Paid) {
                throw ValidationException::withMessages([
                    "installments.{$index}.status" => __('payments.invoicedRateNotTickable'),
                ]);
            }
        }
    }
}
