<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoicePaymentRule;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * #408. An issued invoice with the wrong amount or the wrong recipient is
 * retired, never rewritten: the number stays allocated, the PDF stays
 * readable, and the correction is a new document (GoBD Rz. 93,
 * § 31 Abs. 5 UStDV).
 *
 * Money already booked on it is refused rather than handled. That is a
 * Gutschrift (#409) or an Ausfallhonorar, and which of the two it is comes
 * out of the contract — not out of this button.
 *
 * #480: every rate the invoice carries goes with it, in one transaction.
 * Korrektur hands each amount back to its plan as a fresh scheduled rate, so
 * the total stands; Wegfall lowers the total instead. The sum trigger
 * (2026_09_14_000200) ignores the cancelled rows. An invoice without a plan
 * has nothing to hand back to.
 */
class CancelInvoice
{
    public function __invoke(
        Invoice $invoice,
        CancellationKind $kind,
        string $reason,
        ?User $actor = null,
    ): Invoice {
        if ($invoice->isCancelled()) {
            throw ValidationException::withMessages(['kind' => __('payments.cancelNotInvoiced')]);
        }

        if ($invoice->installments->contains->isUndatedTick()) {
            throw ValidationException::withMessages(['kind' => __('payments.cancelUndatedRefused')]);
        }

        if ($invoice->installments->sum('paid_amount') > 0) {
            throw ValidationException::withMessages(['kind' => self::paidRefusedMessage($invoice)]);
        }

        // Their Gutschriften correct VAT that only this Schlussrechnung states.
        if ($invoice->offset_amount > 0 && InvoiceFigures::offsetDeposits($invoice)->contains(
            fn (Invoice $deposit) => $deposit->creditNotes->flatMap->tax_lines->contains(fn (array $line) => $line['rate'] > 0)
        )) {
            throw ValidationException::withMessages(['kind' => __('payments.cancelOffsetCredited')]);
        }

        return DB::transaction(function () use ($invoice, $kind, $reason, $actor) {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
                PaymentPlan::query()->where('case_id', $invoice->case_id)->lockForUpdate()->first();
            }

            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw ValidationException::withMessages(['kind' => __('payments.cancelNotInvoiced')]);
            }

            // The Schlussrechnung deducts this one; without it the VAT would be stated twice.
            $final = self::deductingInvoice($locked);

            if ($final !== null) {
                throw ValidationException::withMessages(['kind' => __('payments.cancelOffsetDeducted', ['number' => $final->number])]);
            }

            $installments = PaymentInstallment::query()
                ->where('invoice_id', $locked->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->sortBy(['sort_order', 'id'])
                ->values();

            if ($installments->contains->isUndatedTick()) {
                throw ValidationException::withMessages(['kind' => __('payments.cancelUndatedRefused')]);
            }

            if ($installments->sum('paid_amount') > 0) {
                $locked->setRelation('installments', $installments);

                throw ValidationException::withMessages(['kind' => self::paidRefusedMessage($locked)]);
            }

            $paidRates = $installments->filter(fn (PaymentInstallment $row) => $row->status === PaymentInstallmentStatus::Paid);

            if ($paidRates->isNotEmpty()) {
                $paidRates->load(['plan', 'invoice.creditNotes', 'stripeCheckoutSettlements']);
                $undoable = $paidRates->every(fn (PaymentInstallment $row) => UndoInstallmentPayment::allowed($row));

                throw ValidationException::withMessages([
                    'kind' => __($undoable ? 'payments.cancelAmountlessUndoRefused' : 'payments.cancelAmountlessRefused'),
                ]);
            }

            if ($installments->isNotEmpty()) {
                InvoicePaymentRule::expireOpenStripeSessions($installments->first(), errorKey: 'kind');
            }

            $locked->update([
                'cancelled_at' => now(),
                'cancellation_kind' => $kind,
                'cancellation_reason' => $reason,
            ]);

            foreach ($installments as $installment) {
                $this->retire($installment, $kind);
            }

            AuditLogger::record(
                event: 'payments.invoice.cancelled',
                actor: $actor,
                context: ['number' => $locked->number, 'kind' => $kind->value, 'reason' => $reason],
                subject: $locked->public_id,
                projectId: $locked->case_id,
            );

            return $locked;
        }, 3);
    }

    private static function deductingInvoice(Invoice $deposit): ?Invoice
    {
        if ($deposit->case_id === null || $deposit->vat_mode !== 'small_business') {
            return null;
        }

        return Invoice::query()
            ->where('case_id', $deposit->case_id)
            ->whereNull('cancelled_at')
            ->where('offset_amount', '>', 0)
            ->get()
            ->first(fn (Invoice $final) => InvoiceFigures::offsetDeposits($final)->contains('id', $deposit->id));
    }

    private static function paidRefusedMessage(Invoice $invoice): string
    {
        $invoice->loadMissing(['items.installment', 'installments.plan.case']);
        $figures = InvoiceFigures::forInvoice($invoice);

        if (! $invoice->isOrderCancelled() && count($figures->rates) > 1 && $invoice->paidAmount() < $figures->gross) {
            return $invoice->isImported()
                ? __('payments.cancelMixedVatPartialPaidImported')
                : __('payments.cancelMixedVatPartialPaidOutsideAuri');
        }

        return __('payments.cancelPaidRefused');
    }

    private function retire(PaymentInstallment $installment, CancellationKind $kind): void
    {
        $label = $installment->plan === null ? null : PaymentPlanData::labelForInstallment($installment);

        $installment->update([
            'status' => PaymentInstallmentStatus::Cancelled,
            'cancelled_at' => now(),
        ]);

        if ($installment->plan === null) {
            return;
        }

        if ($kind === CancellationKind::Correction) {
            $installment->plan->installments()->create([
                'amount' => $installment->amount,
                'due_on' => $installment->due_on,
                'title' => $label,
                'status' => PaymentInstallmentStatus::Scheduled,
                'awaits_invoice' => true,
                'quote_id' => $installment->quote_id,
                'sort_order' => $installment->sort_order,
            ]);
        } else {
            $installment->plan->decrement('total', $installment->amount);
        }
    }
}
