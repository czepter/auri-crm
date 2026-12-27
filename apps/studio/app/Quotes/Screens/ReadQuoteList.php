<?php

namespace App\Quotes\Screens;

use App\Crm\Models\ClientCase;
use App\Payments\Data\PaymentPlanData;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;

/**
 * The quote tab of an inquiry and of a project: every quote as a row and what
 * the client pays. A quote is edited on its own page, not here.
 */
class ReadQuoteList
{
    public function __invoke(ClientCase $project): array
    {
        $quotes = $project->quotes()->with(['items', 'predecessor', 'paymentStages'])->get()
            ->sortByDesc(fn (Quote $quote) => [$quote->status === QuoteStatus::Draft, ($quote->sent_at ?? $quote->created_at)->getTimestamp()])
            ->values();

        // Gezahlt wird nach dem angenommenen Angebot, bis dahin nach dem
        // jüngsten, das noch gilt.
        $own = $quotes->reject(fn (Quote $quote) => $quote->isImported());
        $payable = $own->firstWhere('status', QuoteStatus::Accepted)
            ?? $own->first(fn (Quote $quote) => $quote->status !== QuoteStatus::Superseded);

        $plan = $project->paymentPlan;
        $planData = $plan === null
            ? null
            : PaymentPlanData::fromModel($plan->load('installments.invoice.creditNotes', 'installments.invoice.installments'));

        return [
            'quotes' => QuoteData::collect($quotes),
            // Once booked, the plan is what gets charged; CreatePaymentPlan
            // split it from the same stages.
            'payments' => match (true) {
                $planData !== null => [
                    'number' => $payable?->number,
                    'rows' => collect($planData->installments)
                        ->map(fn ($installment) => [
                            'label' => $installment->label,
                            'amount' => $installment->amount,
                            'quoteNumber' => $installment->quoteNumber,
                            'unclear' => $installment->unclear,
                        ])
                        ->all(),
                    'plan' => $planData,
                ],
                $payable !== null => ['number' => $payable->number, 'rows' => $payable->paymentSplit()],
                default => null,
            },
        ];
    }
}
