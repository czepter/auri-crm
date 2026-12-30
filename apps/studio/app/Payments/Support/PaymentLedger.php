<?php

namespace App\Payments\Support;

use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Payments\Models\CreditNote;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single server source for monthly cash refunds across dashboards and cash-flow
 * reports so legacy Paid rows (paid_amount = 0) and cross-month legacy credit
 * notes without refund_amount are neither swallowed nor double-counted.
 */
class PaymentLedger
{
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
