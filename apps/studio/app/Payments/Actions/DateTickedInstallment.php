<?php

namespace App\Payments\Actions;

use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Outside UpdatePaymentPlan because a settled plan and an issued rate take the date too. */
class DateTickedInstallment
{
    public function __invoke(PaymentInstallment $installment, string $paidOn, ?User $actor = null): void
    {
        DB::transaction(function () use ($installment, $paidOn, $actor) {
            $current = $installment->newQuery()->lockForUpdate()->findOrFail($installment->id);

            abort_unless($current->isIncompleteTick(), 422);

            $current->update(['paid_on' => $paidOn, 'paid_amount' => $current->amount]);

            AuditLogger::record(
                event: 'payment_installment.tick_dated',
                actor: $actor,
                context: ['paid_on' => $paidOn, 'amount' => (int) $current->amount],
                subject: $current->public_id,
                projectId: $current->case()?->id,
            );
        });
    }
}
