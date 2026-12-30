<?php

namespace App\Payments\Data;

use App\Crm\Models\ClientCase;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoicePaymentRule;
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
    public int $paidTotal;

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

        $plan = new self(
            id: $case->paymentPlan?->public_id ?? '',
            total: (int) $live->sum('amount'),
            openTotal: (int) $live->filter->isOwedInPortal()->sum(fn (PaymentInstallment $row) => $row->openAmountAfterCredits()),
            reference: $case->paymentPlan?->reference,
            settledOn: $case->paymentPlan?->settled_at?->format('Y-m-d'),
            installments: $rows->map(function (PaymentInstallment $row) {
                $data = PortalInstallmentData::fromModel($row, self::labelForInstallment($row), includeStudioSignals: false);
                $data->remaining = $row->openAmountAfterCredits();
                $data->portalState = $row->portalState();
                if ($data->portalState === 'paid' && $row->status !== PaymentInstallmentStatus::Paid) {
                    $data->statusLabel = __('payments.credited');
                }
                $data->stripeProcessing = InvoicePaymentRule::hasPendingStripePayment($row);
                $data->stripePayable = InvoicePaymentRule::allowsStripeCheckout($row);

                return $data;
            })->all(),
        );
        $plan->paidTotal = (int) $live->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount());

        return $plan;
    }
}
