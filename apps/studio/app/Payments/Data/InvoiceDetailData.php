<?php

namespace App\Payments\Data;

use App\Documents\Data\TimelineEntryData;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The invoice as a page of its own: positions, sums, where it came from and what happened to it. */
#[TypeScript]
class InvoiceDetailData extends Data
{
    /**
     * @param  list<array{title: string, description: ?string, quantity: int, unitPrice: int, total: int, gross: int}>  $items
     * @param  list<TimelineEntryData>  $timeline  next steps first, then newest first
     * @param  list<array{id: string, label: string, paidOn: string}>  $editableTicks
     */
    public function __construct(
        public InvoiceRowData $row,
        public ?string $recipient,
        public ?string $quoteId,
        public ?string $quoteNumber,
        public array $items,
        public int $net,
        public int $vat,
        public int $gross,
        public string $vatRate,
        /** @var list<array{rate: int, net: int, vat: int}> */
        public array $taxLines,
        public array $timeline,
        public ?string $undoablePaymentId,
        public ?string $undatedTickId,
        // Wie in InvoiceSent: config('portal.url') statt route(), die
        // Portal-Route existiert im Admin-Prozess nicht.
        public ?string $portalUrl,
        public array $editableTicks = [],
        /** @var list<array{id: string, label: string, paidAmount: int, paidOn: ?string}> */
        public array $undoablePayments = [],
        public bool $stripeRefundReviewNeeded = false,
        public bool $hasStripePayment = false,
    ) {}

    /**
     * @param  list<TimelineEntryData>  $reminders  what Automation knows about this invoice, which Payments may not read itself
     * @param  array<int, CarbonImmutable>  $legacySent
     */
    public static function fromModel(Invoice $invoice, array $reminders = [], array $legacySent = []): self
    {
        $invoice->loadMissing(['items.installment', 'installments.plan', 'installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes.stripeRefundSkippedBy', 'contact', 'case', 'views']);

        $figures = InvoiceFigures::forInvoice($invoice);
        $unclear = $invoice->installments->first()?->hasUnclearQuote() === true;
        $quote = $unclear || $invoice->case === null || $invoice->isImported() ? null : $invoice->installments->first()?->acceptedQuote() ?? Quote::query()
            ->own()
            ->where('case_id', $invoice->case_id)
            ->where('status', QuoteStatus::Accepted)
            ->latest('accepted_at')
            ->first();

        $editableTicks = $invoice->isCancelled()
            ? []
            : $invoice->installments
                ->filter(fn (PaymentInstallment $row) => $row->isEditableTick() && ! $row->isUndatedTick())
                ->map(fn (PaymentInstallment $row) => [
                    'id' => $row->public_id,
                    'label' => PaymentPlanData::labelForInstallment($row),
                    'paidOn' => $row->paid_on->format('Y-m-d'),
                ])
                ->values()
                ->all();

        $undoableRates = $invoice->installments
            ->filter(fn (PaymentInstallment $row) => UndoInstallmentPayment::allowed($row))
            ->sortBy(fn (PaymentInstallment $row) => [$row->sort_order, $row->due_on?->format('Y-m-d') ?? '', $row->id])
            ->values();

        $itemGrosses = self::itemGrosses($invoice, $figures);

        return new self(
            row: InvoiceRowData::fromModel($invoice, $legacySent),
            recipient: InvoiceMergeData::storedRecipient($invoice)['name'] ?? $invoice->contact?->name,
            quoteId: $quote?->public_id,
            quoteNumber: $quote?->number,
            items: $invoice->items->values()->map(fn (InvoiceItem $item, int $index) => [
                'title' => $item->title,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unitPrice' => (int) $item->unit_price,
                'total' => $item->asQuoteItem()->discountedLineTotal(),
                // What the line costs the client, for a Gutschrift that takes lines back.
                'gross' => $itemGrosses[$index] ?? 0,
            ])->all(),
            net: $figures->net,
            vat: $figures->vat,
            gross: $figures->gross,
            vatRate: $figures->rateLabel(),
            taxLines: $figures->rates,
            timeline: self::timeline($invoice, $reminders),
            undoablePaymentId: $undoableRates->count() === 1 ? $undoableRates->first()->public_id : null,
            undatedTickId: $invoice->installments->first->isUndatedTick()?->public_id,
            portalUrl: ! $invoice->isImported() && $invoice->case?->portal_visible
                ? config('portal.url')."/projekte/{$invoice->case->public_id}/zahlungen/{$invoice->public_id}"
                : null,
            editableTicks: $editableTicks,
            undoablePayments: $undoableRates->map(fn (PaymentInstallment $row) => [
                'id' => $row->public_id,
                'label' => PaymentPlanData::labelForInstallment($row),
                'paidAmount' => (int) $row->paid_amount,
                'paidOn' => $row->paid_on?->format('Y-m-d'),
            ])->all(),
            stripeRefundReviewNeeded: $invoice->creditNotes->contains('refund_allocation_unclear', true),
            hasStripePayment: $invoice->installments->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled()),
        );
    }

    /**
     * @param  list<TimelineEntryData>  $reminders
     * @return list<TimelineEntryData>
     */
    private static function timeline(Invoice $invoice, array $reminders): array
    {
        $entries = [TimelineEntryData::at('created', $invoice->issued_at)];

        if ($invoice->sent_at !== null) {
            $entries[] = TimelineEntryData::at('sent', $invoice->sent_at);
        }

        $opened = $invoice->views->where('counts', true)->min('viewed_at');

        if ($opened !== null) {
            $entries[] = TimelineEntryData::at('viewed', $opened);
        }

        foreach ($invoice->installments->whereNotNull('paid_on') as $row) {
            $entries[] = TimelineEntryData::at('paid', $row->paid_on, amount: (int) $row->paid_amount);
        }

        foreach ($invoice->creditNotes as $note) {
            $entries[] = TimelineEntryData::at('credited', $note->issued_at, amount: (int) $note->amount);
        }

        foreach ($invoice->installments as $row) {
            foreach ($row->stripeCheckoutSettlements->where('applied', false) as $conflict) {
                $entries[] = TimelineEntryData::at(
                    'stripeConflict',
                    $conflict->created_at,
                    detail: $conflict->payment_intent_id ?: $conflict->session_id,
                    amount: $conflict->amount,
                );
            }
        }

        if ($invoice->cancelled_at !== null) {
            $entries[] = TimelineEntryData::at('cancelled', $invoice->cancelled_at);
        }

        return TimelineEntryData::newestFirst([...$entries, ...$reminders]);
    }

    /**
     * Exact gross per item reconciling invoice discounts and per-line rounding
     * to the invoice total, so credit note selection never exceeds or drifts
     * from what the invoice actually billed.
     *
     * @return list<int>
     */
    public static function itemGrosses(Invoice $invoice, ?InvoiceFigures $figures = null): array
    {
        $figures ??= InvoiceFigures::forInvoice($invoice);
        $items = $invoice->items->values();
        $grosses = [];
        $pickedTotal = 0;
        $freeRaw = [];

        foreach ($items as $index => $item) {
            if ($item->installment !== null) {
                $amount = (int) $item->installment->amount;
                $grosses[$index] = $amount;
                $pickedTotal += $amount;
            } else {
                $freeRaw[$index] = max(0, InvoiceFigures::forPositions(collect([$item]), null, null, $invoice->isImported(), $invoice)->gross);
            }
        }

        if ($freeRaw !== []) {
            $freeTarget = max(0, $figures->gross - $pickedTotal);
            $rawSum = array_sum($freeRaw);

            if ($rawSum === 0) {
                foreach (array_keys($freeRaw) as $index) {
                    $grosses[$index] = 0;
                }
            } elseif ($rawSum === $freeTarget) {
                foreach ($freeRaw as $index => $raw) {
                    $grosses[$index] = $raw;
                }
            } else {
                $allocated = 0;
                $remainders = [];

                foreach ($freeRaw as $index => $raw) {
                    $exact = ($freeTarget * $raw) / $rawSum;
                    $floor = (int) floor($exact);
                    $grosses[$index] = $floor;
                    $allocated += $floor;
                    $remainders[$index] = $exact - $floor;
                }

                arsort($remainders);
                $leftover = $freeTarget - $allocated;

                foreach (array_keys($remainders) as $index) {
                    if ($leftover <= 0) {
                        break;
                    }

                    $grosses[$index]++;
                    $leftover--;
                }
            }
        }

        ksort($grosses);

        return array_values($grosses);
    }
}
