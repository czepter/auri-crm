<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Support\AuditLogger;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes back a manually recorded payment on an invoice only when a single rate
 * carries a payment; invoices with payments across multiple rates must be undone
 * per installment so earlier payments on other rates are never wiped.
 */
class UndoInvoicePayment
{
    public function __invoke(Invoice $invoice, ?User $actor = null): Invoice
    {
        DB::transaction(function () use ($invoice, $actor): void {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
            }

            $lockedInvoice = Invoice::query()
                ->with(['creditNotes'])
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            $installments = PaymentInstallment::query()
                ->where('invoice_id', $lockedInvoice->id)
                ->with(['plan', 'stripeCheckoutSettlements'])
                ->orderBy('due_on')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $installments->each->setRelation('invoice', $lockedInvoice);

            $recorded = $installments->filter(
                fn (PaymentInstallment $row) => in_array($row->status, [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial], true),
            );

            if ($recorded->count() > 1) {
                throw ValidationException::withMessages(['installment' => __('payments.undoInvoiceMultipleRates')]);
            }

            $current = $recorded->first();

            if ($current === null || ! UndoInstallmentPayment::allowed($current)) {
                throw new DomainException("Payments on invoice {$lockedInvoice->public_id} cannot be undone.");
            }

            $context = [
                'method' => $current->settled_via?->value,
                'paid_on' => $current->paid_on?->format('Y-m-d'),
                'reference' => $current->payment_reference,
                'amount' => (int) $current->paid_amount,
            ];

            $current->update([
                'status' => PaymentInstallmentStatus::Invoiced,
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

        return $invoice->fresh('installments');
    }
}
