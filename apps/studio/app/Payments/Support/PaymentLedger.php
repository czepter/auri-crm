<?php

namespace App\Payments\Support;

use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Payments\Models\CreditNote;
use App\Payments\Models\PaymentInstallment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Single server source for monthly cash refunds and net-paid plan totals
 * across dashboards, cash-flow reports, project views, and portal screens.
 */
class PaymentLedger
{
    /**
     * Net paid cash (cents) across $live installments after subtracting
     * refunded credit notes attributable to those installments.
     *
     * @param  Collection<int, PaymentInstallment>  $live
     */
    public static function netPaidForInstallments(Collection $live): int
    {
        $grossPaid = (int) $live->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount());

        if ($grossPaid <= 0) {
            return 0;
        }

        $refunded = 0;

        foreach ($live->filter(fn (PaymentInstallment $row) => $row->invoice_id !== null)->groupBy('invoice_id') as $groupRows) {
            $invoice = $groupRows->first()?->invoice;

            if ($invoice === null) {
                continue;
            }

            $refunded += InvoiceFigures::refundedForInstallmentGroup($invoice, $groupRows);
        }

        return max(0, $grossPaid - $refunded);
    }

    public static function refundedInWindow(
        CarbonInterface $fromUtc,
        CarbonInterface $toUtc,
        ?ProjectType $type = null,
        bool $ownOnly = true,
    ): int {
        $query = CreditNote::query()
            ->when($ownOnly, fn (Builder $q) => $q->own())
            ->where('issued_at', '>=', $fromUtc)
            ->where('issued_at', '<', $toUtc)
            ->whereHas('invoice', function (Builder $invoice) use ($type): void {
                $invoice->whereNull('cancelled_at');

                if ($type !== null) {
                    $invoice->whereIn('case_id', ClientCase::query()->select('id')->where('type', $type->value));
                }
            })
            ->with(['invoice.installments', 'invoice.creditNotes']);

        $windowCredits = $query->get(['id', 'invoice_id', 'issued_at', 'amount', 'refund_amount', 'imported_at']);

        return (int) $windowCredits
            ->groupBy('invoice_id')
            ->sum(function ($notes) use ($fromUtc, $toUtc): int {
                $invoice = $notes->first()->invoice;

                if ($invoice === null) {
                    return (int) $notes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());
                }

                $capLeft = $invoice->effectivePaidAmount();
                $windowSum = 0;

                foreach ($invoice->creditNotes->sortBy([['issued_at', 'asc'], ['id', 'asc']]) as $note) {
                    if ($capLeft <= 0) {
                        break;
                    }

                    $applied = min($capLeft, $note->effectiveRefundAmount());
                    $capLeft -= $applied;

                    if ($note->issued_at->gte($fromUtc) && $note->issued_at->lt($toUtc)) {
                        $windowSum += $applied;
                    }
                }

                return $windowSum;
            });
    }
}
