<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Outside UpdatePaymentPlan because a settled plan and an issued rate take the date too. */
class DateTickedInstallment
{
    public function __invoke(PaymentInstallment $installment, string $paidOn, ?User $actor = null): void
    {
        $caseId = $installment->plan?->case_id ?? $installment->invoice?->case_id;

        DB::transaction(function () use ($installment, $caseId, $paidOn, $actor) {
            if ($caseId !== null) {
                ClientCase::query()->whereKey($caseId)->lockForUpdate()->first();
            }

            $current = $installment->newQuery()->lockForUpdate()->findOrFail($installment->id);

            abort_unless($current->isEditableTick(), 422);

            $from = $current->paid_on?->format('Y-m-d');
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
