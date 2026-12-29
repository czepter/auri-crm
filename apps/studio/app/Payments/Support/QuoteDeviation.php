<?php

namespace App\Payments\Support;

use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;
use Illuminate\Support\Collection;

/**
 * How far a quote's rates, less what was credited, are off the quote. The
 * studio is told at its Schlussrate and confirms an amount, not an invoice, so
 * a Korrektur of the Schlussrechnung does not ask again.
 */
final class QuoteDeviation
{
    /**
     * Null away from the Schlussrate, within a cent and once confirmed.
     * invoiceId is null while the rate is not issued yet.
     *
     * @return ?array{quote: string, billed: int, gross: int, difference: int, invoiceId: ?string}
     */
    public static function for(PaymentInstallment $rate): ?array
    {
        $quote = $rate->assignedQuote();

        if ($quote?->status !== QuoteStatus::Accepted || $rate->plan === null) {
            return null;
        }

        $group = $rate->groupRows();
        $carrier = $rate->isInvoiced()
            ? $group->last(fn (PaymentInstallment $row) => (bool) $row->invoice?->was_final)
            : $group->last();

        if (! $carrier?->is($rate)) {
            return null;
        }

        $gross = $quote->gross();
        $difference = self::difference($rate) ?? 0;

        if (abs($difference) <= 1 || $difference === self::confirmed($rate)) {
            return null;
        }

        return [
            'quote' => (string) $quote->number,
            'billed' => $gross + $difference,
            'gross' => $gross,
            'difference' => $difference,
            'invoiceId' => $rate->invoice?->public_id,
        ];
    }

    public static function difference(PaymentInstallment $rate): ?int
    {
        $quote = $rate->assignedQuote();

        if ($quote === null) {
            return null;
        }

        $group = $rate->groupRows();
        $credited = (int) $group
            ->filter(fn (PaymentInstallment $row) => $row->invoice !== null)
            ->groupBy('invoice_id')
            ->sum(fn (Collection $rows) => InvoiceFigures::rateCreditedAmount($rows->first()->invoice, (int) $rows->sum('amount')));
        $freeBilled = (int) QuoteLines::freeInvoiceBilling($quote)->sum('billed');

        return (int) $group->sum('amount') - $credited + $freeBilled - $quote->gross();
    }

    private static function confirmed(PaymentInstallment $rate): ?int
    {
        return Invoice::query()
            ->where('was_final', true)
            ->whereNotNull('confirmed_deviation')
            ->whereHas('installments', fn ($query) => $query->where('payment_plan_id', $rate->payment_plan_id))
            ->with('installments.plan.case')
            ->orderByDesc('id')
            ->get()
            ->first(fn (Invoice $invoice) => $invoice->installments->contains(fn (PaymentInstallment $row) => $row->quoteGroupKey() === $rate->quoteGroupKey()))
            ?->confirmed_deviation;
    }
}
