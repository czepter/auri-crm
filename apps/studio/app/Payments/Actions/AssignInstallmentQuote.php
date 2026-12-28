<?php

namespace App\Payments\Actions;

use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignInstallmentQuote
{
    public function __invoke(PaymentInstallment $installment, Quote $quote, ?User $actor = null): PaymentInstallment
    {
        return DB::transaction(function () use ($installment, $quote, $actor) {
            $row = PaymentInstallment::query()
                ->with('plan')
                ->lockForUpdate()
                ->findOrFail($installment->id);

            $refusal = match (true) {
                $row->plan === null => 'payments.invoiceOnePlan',
                $row->isCancelled() => 'payments.cancelledNotIssuable',
                $row->isInvoiced() => 'payments.alreadyInvoiced',
                $row->quote_id !== null => 'payments.quoteAlreadyAssigned',
                $quote->case_id !== $row->plan->case_id
                    || $quote->isImported()
                    || $quote->status !== QuoteStatus::Accepted => 'payments.quoteNotAcceptedForCase',
                default => null,
            };

            if ($refusal !== null) {
                throw ValidationException::withMessages(['quote_id' => __($refusal)]);
            }

            $row->update(['quote_id' => $quote->id]);

            AuditLogger::record(
                event: 'payments.installment.quote_assigned',
                actor: $actor,
                context: ['quote' => $quote->public_id, 'quote_number' => $quote->number],
                subject: $row->public_id,
                projectId: $row->plan->case_id,
            );

            return $row->fresh(['quote', 'plan.case', 'invoice.creditNotes', 'invoice.installments']);
        });
    }
}
