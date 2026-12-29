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
 * Mockup 01's *Zahlungen* column: money the machine has already chased and
 * not got.
 *
 * The mockup's second row, an installment never issued, arrived with
 * AURIC-94: a due rate without an invoice is planned for the client, so the
 * row asks for the invoice instead of a call. One per project, because the
 * invoice form it opens is one per project.
 *
 * The gate is overdue_notified_at rather than an AutomationRun count:
 * DetectOverdueInstallments already stamps the moment the studio's own scan
 * first noticed, and the Stripe webhook stamps the same field. That is the
 * dunning trail the mockup's row actually describes.
 */
class ReadPaymentColumn
{
    private const DUNNING_EXHAUSTED_DAYS = 3;

    /**
     * @return Collection<int, DomainRowData>
     */
    public function __invoke(?User $viewer = null): Collection
    {
        $viewer ??= auth('staff')->user();

        $mine = fn ($query) => $query->when($viewer !== null, fn ($query) => $query->whereHas(
            'plan',
            fn ($query) => $query->whereIn(
                'case_id',
                ClientCase::query()->visibleTo($viewer)->select('cases.id'),
            ),
        ));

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

        return $uninvoiced->concat(PaymentInstallment::query()
            ->where('status', PaymentInstallmentStatus::Scheduled)
            ->late()
            ->invoiced()
            ->whereNotNull('overdue_notified_at')
            ->where('overdue_notified_at', '<=', now()->subDays(self::DUNNING_EXHAUSTED_DAYS))
            ->tap($mine)
            ->with('plan.case')
            ->orderBy('overdue_notified_at')
            ->get()
            ->map(function (PaymentInstallment $installment) {
                $project = $installment->plan->case;
                $days = (int) $installment->payableOn()->copy()->startOfDay()->diffInDays(today());

                return new DomainRowData(
                    projectId: $project->public_id,
                    who: $project->name,
                    what: 'Rate überfällig',
                    emphasis: "seit {$days} Tagen",
                    whatTail: sprintf(
                        '%s',
                        Number::currency($installment->amount / 100, 'EUR', 'de', 0),
                    ),
                    action: RowActionData::tel('Anrufen', $project->primaryContact()?->phone),
                    hot: true,
                );
            }))
            ->values();
    }
}
