<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Support\AuditLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Takes back a payment staff recorded by hand. A Stripe settlement stays: the
 * money moved there, and a Gutschrift or Storno has already built on the
 * payment. What InstallmentPaid triggered (studio mail, automation tasks)
 * is not recalled.
 */
class UndoInstallmentPayment
{
    public static function allowed(PaymentInstallment $installment): bool
    {
        $invoice = $installment->invoice;

        return in_array($installment->status, [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial], true)
            && $installment->settled_via !== SettledVia::Stripe
            && $installment->plan?->settled_at === null
            && ($invoice === null || (! $invoice->isCancelled() && $invoice->creditNotes->isEmpty()));
    }

    public function __invoke(PaymentInstallment $installment, ?User $actor = null): PaymentInstallment
    {
        $caseId = $installment->plan?->case_id ?? $installment->invoice?->case_id;

        DB::transaction(function () use ($installment, $caseId, $actor) {
            if ($caseId !== null) {
                ClientCase::query()->whereKey($caseId)->lockForUpdate()->first();
            }

            $current = $installment->newQuery()->lockForUpdate()->findOrFail($installment->id);

            if (! self::allowed($current)) {
                throw new DomainException("Payment on installment {$current->public_id} cannot be undone.");
            }

            $context = [
                'method' => $current->settled_via?->value,
                'paid_on' => $current->paid_on?->format('Y-m-d'),
                'reference' => $current->payment_reference,
                'amount' => (int) $current->paid_amount,
            ];

            $current->update([
                'status' => $current->isInvoiced() ? PaymentInstallmentStatus::Invoiced : PaymentInstallmentStatus::Scheduled,
                'paid_amount' => 0,
                'paid_on' => null,
                'settled_via' => null,
                'payment_reference' => null,
            ]);

            AuditLogger::record(
                event: 'payment_installment.payment_undone',
                actor: $actor,
                context: $context,
                subject: $current->public_id,
                projectId: $current->case()?->id,
            );
        }, 3);

        return $installment->fresh();
    }
}
