<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Outside UpdatePaymentPlan because a settled plan and an issued rate take the date too. */
class DateTickedInstallment
{
    public function __invoke(
        PaymentInstallment $installment,
        string $paidOn,
        ?User $actor = null,
        bool $checkExpected = false,
        ?string $expectedPaidOn = null,
    ): void {
        $caseId = $installment->plan?->case_id ?? $installment->invoice?->case_id;

        DB::transaction(function () use ($installment, $caseId, $paidOn, $actor, $checkExpected, $expectedPaidOn) {
            if ($caseId !== null) {
                ClientCase::query()->whereKey($caseId)->lockForUpdate()->first();
            }

            $current = $installment->newQuery()->lockForUpdate()->find($installment->id);

            if ($current === null) {
                throw ValidationException::withMessages(['installment' => __('payments.tickDateMissing')]);
            }

            if ($current->isCancelled() || $current->invoice?->isCancelled()) {
                throw ValidationException::withMessages(['installment' => __('payments.tickDateCancelled')]);
            }

            if (! $current->isEditableTick()) {
                throw ValidationException::withMessages(['installment' => __('payments.tickDateNotEditable')]);
            }

            $from = $current->paid_on?->format('Y-m-d');

            if ($checkExpected && $from !== $expectedPaidOn) {
                $message = $current->paid_on === null
                    ? __('payments.tickDateChangedToUndated')
                    : __('payments.tickDateChanged', ['date' => $current->paid_on->format('d.m.Y')]);

                throw ValidationException::withMessages(['paid_on' => $message]);
            }

            $update = ['paid_on' => $paidOn];

            if ((int) $current->paid_amount === 0) {
                $update['paid_amount'] = $current->amount;
            }

            $current->update($update);

            AuditLogger::record(
                event: $from === null ? 'payment_installment.tick_dated' : 'payment_installment.paid_on_changed',
                actor: $actor,
                context: $from === null
                    ? ['paid_on' => $paidOn, 'amount' => (int) $current->paid_amount]
                    : ['from' => $from, 'to' => $paidOn, 'amount' => (int) $current->paid_amount],
                subject: $current->public_id,
                projectId: $current->case()?->id,
            );
        }, 3);
    }
}
