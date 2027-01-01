<?php

namespace App\Payments\Data;

use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\QuoteDeviation;
use App\Payments\Support\QuoteLines;
use App\Payments\Support\ServiceDate;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class PaymentInstallmentData extends Data
{
    public function __construct(
        public string $id,
        public int $amount,
        public string $dueOn,
        // AURIC-341: what the client reads; dueOn stays the plan's date.
        public string $payableOn,
        public string $status,
        public string $statusLabel,
        public int $sortOrder,
        // Mockup 04-auftrag's "Anzahlung" / "2. Rate" / "Restbetrag" — derived
        // from position by PaymentPlanData::fromModel() rather than a stored
        // column. Sent alongside the raw fields rather than left for the
        // client to compute, the same reasoning QuoteItemData sends
        // isIncluded and lineTotal already resolved.
        public string $label,
        // T-07: how, when and under what reference this installment was
        // actually settled — null until App\Payments\Actions\
        // MarkInstallmentPaid writes all three together. Never a Stripe key
        // or anything else T-07 keeps out of a response body.
        public ?string $settledVia,
        public ?string $settledViaLabel,
        public ?string $paidOn,
        public ?string $paymentReference,
        // #414: what has arrived and what is still owed. `remaining` is sent
        // resolved because both the admin dialog's prefill and the portal's
        // pay button charge exactly it, and two subtractions is two chances
        // to disagree with what Stripe is handed.
        public int $paidAmount,
        public int $remaining,
        // Derived, not stored: the same "still owed, due date passed"
        // condition App\Payments\Actions\DetectOverdueInstallments queries
        // for its own scan, minus that action's overdue_notified_at guard —
        // that column only dedupes the one-time notification event and is
        // never a second source of truth for whether a row is late.
        public bool $isLate,
        // #408: the day the rate was cancelled with its invoice, for the
        // "Storniert" line the client reads.
        public ?string $cancelledOn,
        // M-06: the issued invoice. `invoiceNumber` is also the Verwendungszweck
        // the client transfers under — T-07's plan-level reference stopped
        // being allocated once real invoice numbers existed, because every
        // one it drew left a hole in the invoice sequence.
        // `hasInvoiceDocument` is false between issue and render: the number
        // exists the moment the action runs, the PDF only after Gotenberg
        // returns, and a download link offered in that window would 404.
        public ?string $invoiceId,
        public ?string $invoiceNumber,
        public ?string $invoicedOn,
        public bool $hasInvoiceDocument,
        // #409: every Gutschrift written against this rate's invoice. `hasDocument` is
        // false between issue and render, for the same reason
        // hasInvoiceDocument is.
        /** @var list<array{id: string, number: string, amount: int, refundAmount: int, issuedOn: string, hasDocument: bool}> */
        public array $creditNotes,
        public ?string $invoiceStatus,
        public ?string $invoiceStatusLabel,
        public ?string $quoteNumber,
        // Several accepted quotes and no quote_id: the studio has to check what it bills.
        public bool $unclear,
        // The Schlussrate is off its quote and nobody confirmed that yet.
        /** @var ?array{quote: string, billed: int, gross: int, difference: int, invoiceId: ?string} */
        public ?array $deviation,
        /** @var ?array{quote: string, billed: int, gross: int, excess: int} */
        public ?array $doubleBilling = null,
        public bool $covered = false,
        public bool $undoable = false,
        public int $settleCreditable = 0,
        public ?string $serviceDate = null,
    ) {}

    /**
     * $label comes from the caller (PaymentPlanData::fromModel) rather than
     * being derived here — naming "Anzahlung" versus "Restbetrag" needs the
     * whole plan's installment count, which one row alone does not have.
     */
    public static function fromModel(PaymentInstallment $installment, string $label, bool $includeStudioSignals = true): static
    {
        $settledByCredit = $installment->isSettledByCredit();

        return new static(
            id: $installment->public_id,
            amount: $installment->amount,
            dueOn: $installment->due_on->format('Y-m-d'),
            payableOn: $installment->payableOn()->format('Y-m-d'),
            status: $settledByCredit ? 'credited' : $installment->status->value,
            statusLabel: $settledByCredit ? __('payments.credited') : $installment->status->label(),
            sortOrder: $installment->sort_order,
            label: $label,
            settledVia: $installment->settled_via?->value,
            settledViaLabel: $installment->settled_via?->label(),
            paidOn: $installment->paid_on?->format('Y-m-d'),
            paymentReference: $installment->payment_reference,
            paidAmount: (int) $installment->paid_amount,
            remaining: $installment->remaining(),
            isLate: $installment->isLate(),
            cancelledOn: $installment->cancelled_at?->format('Y-m-d'),
            invoiceId: $installment->invoice?->public_id,
            invoiceNumber: $installment->invoice?->number,
            invoicedOn: $installment->invoice?->issued_at->format('Y-m-d'),
            hasInvoiceDocument: $installment->invoice?->pdf_path !== null,
            creditNotes: InvoiceFigures::creditNotesForInstallment($installment),
            invoiceStatus: $installment->invoice?->status(),
            invoiceStatusLabel: $installment->invoice === null ? null : __("payments.invoiceStatus.{$installment->invoice->status()}"),
            quoteNumber: $installment->assignedQuote()?->number,
            unclear: $installment->hasUnclearQuote(),
            deviation: QuoteDeviation::for($installment),
            doubleBilling: $includeStudioSignals ? QuoteLines::doubleBillingForInstallment($installment) : null,
            covered: $includeStudioSignals && $installment->isCoveredByFreeInvoices(),
            undoable: $includeStudioSignals && UndoInstallmentPayment::allowed($installment),
            settleCreditable: $includeStudioSignals ? app(IssueCreditNote::class)->maxSettlementCreditable($installment) : 0,
            serviceDate: $includeStudioSignals ? app(ServiceDate::class)->known($installment->plan?->case)?->toDateString() : null,
        );
    }
}
