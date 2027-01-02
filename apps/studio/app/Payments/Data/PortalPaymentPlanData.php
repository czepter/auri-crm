<?php

namespace App\Payments\Data;

use App\Crm\Models\ClientCase;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoicePaymentRule;
use App\Payments\Support\PaymentLedger;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * AURIC-94: the money on a project as the portal shows it. openTotal is what
 * is owed on issued invoices; a rate still waiting for its invoice is
 * planned and counts toward neither paidTotal nor openTotal. The studio
 * keeps reading PaymentPlanData.
 */
#[TypeScript]
class PortalPaymentPlanData extends PaymentPlanData
{
    /**
     * The plan's rates and every rate of an invoice written outside the plan,
     * each counted once. A cancelled rate stays in the list and drops out of
     * the sums.
     */
    public static function forCase(ClientCase $case): ?self
    {
        $case->load(
            'paymentPlan.installments.invoice.items',
            'paymentPlan.installments.invoice.creditNotes',
            'paymentPlan.installments.invoice.installments.stripeCheckoutSettlements',
            'paymentPlan.installments.invoice.installments.stripeCheckoutSessions',
            'paymentPlan.installments.stripeCheckoutSettlements',
            'paymentPlan.installments.stripeCheckoutSessions',
        );

        $rows = ($case->paymentPlan?->installments ?? collect())
            ->concat(
                Invoice::query()
                    ->own()
                    ->where('case_id', $case->id)
                    ->with(
                        'installments.invoice.items',
                        'installments.invoice.creditNotes',
                        'installments.invoice.installments.stripeCheckoutSettlements',
                        'installments.invoice.installments.stripeCheckoutSessions',
                        'installments.stripeCheckoutSettlements',
                        'installments.stripeCheckoutSessions',
                    )
                    ->get()
                    ->flatMap->installments
            )
            ->unique('id')
            ->sortBy('due_on')
            ->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $live = $rows->reject->isCancelled();

        $total = (int) $live->sum('amount');
        $paidTotal = PaymentLedger::netPaidForInstallments($live);

        return new self(
            id: $case->paymentPlan?->public_id ?? '',
            total: $total,
            openTotal: (int) $live->filter->isOwedInPortal()->sum(fn (PaymentInstallment $row) => $row->remaining()),
            reference: $case->paymentPlan?->reference,
            settledOn: $case->paymentPlan?->settled_at?->format('Y-m-d'),
            installments: $rows->map(function (PaymentInstallment $row) {
                $data = PortalInstallmentData::fromModel($row, self::labelForInstallment($row), includeStudioSignals: false);
                $data->portalState = $row->portalState();
                $data->stripeProcessing = InvoicePaymentRule::hasPendingStripePayment($row);
                $data->stripePayable = InvoicePaymentRule::allowsStripeCheckout($row);

                return $data;
            })->all(),
            paidTotal: $paidTotal,
            paidShare: $total > 0 ? (int) round(($paidTotal / $total) * 100) : 0,
        );
    }
}
