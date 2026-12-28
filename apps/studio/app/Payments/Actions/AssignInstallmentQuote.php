<?php

namespace App\Payments\Actions;

use App\Models\User;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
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
                ->with(['plan', 'invoice.installments', 'invoice.items'])
                ->lockForUpdate()
                ->findOrFail($installment->id);

            $invoice = $row->invoice;

            $refusal = match (true) {
                $row->plan === null => 'payments.invoiceOnePlan',
                $row->isCancelled() => 'payments.cancelledNotIssuable',
                $row->quote_id !== null => 'payments.quoteAlreadyAssigned',
                $quote->case_id !== $row->plan->case_id
                    || $quote->isImported()
                    || $quote->status !== QuoteStatus::Accepted => 'payments.quoteNotAcceptedForCase',
                $invoice !== null && $invoice->installments->contains(fn (PaymentInstallment $sibling) => $sibling->quote_id !== null && $sibling->quote_id !== $quote->id) => 'payments.mixedQuotes',
                $invoice !== null && $this->vatContradicts($invoice, $quote) => 'payments.quoteVatMismatch',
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

    private function vatContradicts(Invoice $invoice, Quote $quote): bool
    {
        $hasFrozenLines = is_array($invoice->tax_lines) && $invoice->tax_lines !== [];

        if ($invoice->vat_mode === null && ! $hasFrozenLines) {
            return false;
        }

        if ($invoice->vat_mode !== null && $quote->vat_mode !== null && $invoice->vat_mode !== $quote->vat_mode) {
            return true;
        }

        $rateLines = $hasFrozenLines ? $this->rateTaxLines($invoice) : [];

        if ($quote->vat_mode === 'small_business') {
            if ($invoice->vat_rate !== null && (int) $invoice->vat_rate !== 0) {
                return true;
            }

            foreach ($rateLines as $line) {
                if ((int) ($line['rate'] ?? 0) !== 0 || (int) ($line['vat'] ?? 0) !== 0) {
                    return true;
                }
            }

            return false;
        }

        $allowedRates = collect($quote->vatLines())
            ->pluck('rate')
            ->map(fn (mixed $rate) => (int) $rate)
            ->unique()
            ->values()
            ->all();

        // Pre-was_final invoices taxed a quote's rate at quote->vat_rate even when its sole line carried another rate.
        if (($allowedRates === [] || $invoice->was_final === null) && $quote->vat_rate !== null) {
            $allowedRates = array_values(array_unique([...$allowedRates, (int) $quote->vat_rate]));
        }

        if ($allowedRates === []) {
            return false;
        }

        if ($hasFrozenLines) {
            foreach ($rateLines as $line) {
                if ((int) ($line['net'] ?? 0) === 0 && (int) ($line['vat'] ?? 0) === 0) {
                    continue;
                }

                if (! in_array((int) ($line['rate'] ?? -1), $allowedRates, true)) {
                    return true;
                }
            }

            return false;
        }

        return $invoice->vat_rate !== null && ! in_array((int) $invoice->vat_rate, $allowedRates, true);
    }

    /**
     * Tax lines of the rate(s) on $invoice alone, excluding free #480 positions.
     *
     * @return list<array{rate: int, net: int, vat: int}>
     */
    private function rateTaxLines(Invoice $invoice): array
    {
        $freeItems = $invoice->items->whereNull('payment_installment_id')->values();

        if ($freeItems->isEmpty()) {
            return $invoice->tax_lines ?? [];
        }

        $byRate = [];

        foreach ($invoice->tax_lines ?? [] as $line) {
            $rate = (int) ($line['rate'] ?? 0);
            $byRate[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0];
            $byRate[$rate]['net'] += (int) ($line['net'] ?? 0);
            $byRate[$rate]['vat'] += (int) ($line['vat'] ?? 0);
        }

        $freeFigures = InvoiceFigures::forPositions(
            $freeItems,
            $invoice->discount_type,
            $invoice->discount_value,
            invoice: $invoice,
        );

        foreach ($freeFigures->rates as $line) {
            $rate = (int) $line['rate'];
            $byRate[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0];
            $byRate[$rate]['net'] -= (int) $line['net'];
            $byRate[$rate]['vat'] -= (int) $line['vat'];
        }

        return array_values(array_filter(
            $byRate,
            fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0,
        ));
    }
}
