<?php

namespace App\Payments\Actions;

use App\Crm\Data\DomainRowData;
use App\Crm\Data\RowActionData;
use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Mockup 01's *Zahlungen* column: due rates missing an invoice, and rates
 * escalated to "Anrufen" 7 days after their automatic 2nd reminder.
 */
class ReadPaymentColumn
{
    /**
     * @return Collection<int, DomainRowData>
     */
    public function __invoke(?User $viewer = null): Collection
    {
        $viewer ??= auth('staff')->user();

        $mine = fn ($query) => $query->when($viewer !== null, fn ($query) => $query->where(fn ($scope) => $scope
            ->whereHas(
                'plan',
                fn ($plan) => $plan->whereIn(
                    'case_id',
                    ClientCase::query()->visibleTo($viewer)->select('cases.id'),
                ),
            )
            ->orWhereHas(
                'invoice',
                fn ($invoice) => $invoice->whereIn(
                    'case_id',
                    ClientCase::query()->visibleTo($viewer)->select('cases.id'),
                ),
            )));

        $uninvoiced = PaymentInstallment::query()
            ->missingInvoice()
            ->tap($mine)
            ->with(['plan.case', 'quote'])
            ->orderBy('due_on')
            ->get()
            ->reject->isCoveredByFreeInvoices()
            ->groupBy('payment_plan_id')
            ->map(function (Collection $rates) use ($viewer) {
                $project = $rates->first()->plan->case;

                return new DomainRowData(
                    projectId: $project->public_id,
                    who: $project->name,
                    what: __('payments.invoiceMissing'),
                    emphasis: null,
                    whatTail: sprintf(
                        ' · %s · %s',
                        __('payments.invoiceMissingDue', ['date' => $rates->first()->due_on->format('d.m.Y')]),
                        Number::currency($rates->sum(fn (PaymentInstallment $rate) => $rate->remaining()) / 100, 'EUR', 'de', 0),
                    ),
                    action: $viewer?->can('managePaymentPlan', $project)
                        ? RowActionData::link(__('payments.issueInvoice'), "/rechnungen/neu?projekt={$project->public_id}")
                        : null,
                );
            });

        $escalated = PaymentInstallment::query()
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->invoiced()
            ->own()
            ->whereNotNull('reminder_escalated_at')
            ->where(fn ($q) => $q->whereNull('payment_plan_id')->orWhereHas('plan', fn ($plan) => $plan->whereNull('settled_at')))
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('cancelled_at')->whereNull('imported_at'))
            ->tap($mine)
            ->with(['plan.case', 'invoice.case', 'invoice.contact', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
            ->orderBy('reminder_escalated_at')
            ->get()
            ->filter(fn (PaymentInstallment $installment) => $installment->case() !== null && $installment->remaining() > 0)
            ->map(function (PaymentInstallment $installment) {
                $project = $installment->case();
                $days = max(0, (int) $installment->payableOn()->copy()->startOfDay()->diffInDays(PaymentInstallment::studioToday()));
                $phone = $project->primaryContact()?->phone ?? $installment->invoice?->contact?->phone;

                return new DomainRowData(
                    projectId: $project->public_id,
                    who: $project->name,
                    what: 'Rate überfällig',
                    emphasis: "seit {$days} Tagen",
                    whatTail: sprintf(
                        ' · %s',
                        Number::currency($installment->remaining() / 100, 'EUR', 'de', 0),
                    ),
                    action: RowActionData::tel('Anrufen', $phone),
                    hot: true,
                );
            });

        return $uninvoiced->concat($escalated)->values();
    }
}
