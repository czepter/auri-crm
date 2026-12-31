<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Support\InvoiceFigures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The Gutschrift form as it stood, one per invoice; no number is drawn until it is issued. */
class CreditNoteDraft extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['invoice_id', 'created_by', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Single server source for draft/builder state and gross amount, shared by
     * CreditNoteDraft::resolvedAmount() (/rechnungen),
     * InvoiceController::creditNoteForm(), and InvoiceController::creditNoteState().
     *
     * @param  array<string, mixed>|null  $payload
     * @param  list<int>|null  $creditedIds
     * @return array{
     *     creditFreeOnly: bool,
     *     refundAmount: int,
     *     creditFullRemainder: bool,
     *     positions: ?list<int>,
     *     amount: int,
     *     effectiveRefundAmount: int,
     *     over: bool,
     *     stripeRefundAmount: ?int,
     * }
     */
    public static function resolveState(
        Invoice $invoice,
        ?array $payload,
        ?array $creditedIds = null,
        ?CreditNoteRefundAttempt $pendingAttempt = null,
        ?int $stripeRefundable = null,
        bool $withoutStripeRefund = false,
    ): array {
        $invoice->loadMissing(['items.installment', 'installments.plan', 'creditNotes', 'case.primaryShoot']);
        $payload ??= [];

        $creditedIds ??= $invoice->creditNotes
            ->flatMap(fn (CreditNote $note) => is_array($note->credited_item_ids) ? $note->credited_item_ids : [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $items = $invoice->items->values();
        $grosses = InvoiceDetailData::itemGrosses($invoice);
        $hasPositionsKey = array_key_exists('positions', $payload) && is_array($payload['positions']);
        $draftPositions = $hasPositionsKey
            ? array_values(array_unique(array_filter(array_map('intval', $payload['positions']), fn (int $pos) => $pos >= 1 && $pos <= $items->count())))
            : null;

        $figures = InvoiceFigures::forInvoice($invoice);
        $hasMixedVat = count($figures->rates) > 1;
        $isOrderCancelled = $invoice->isOrderCancelled();
        $creditable = $invoice->refundableAmount();
        $openPartialUnpaid = $isOrderCancelled ? $invoice->openPartialPlanUnpaidAmount() : 0;
        $openFreeUnpaid = ($isOrderCancelled && $openPartialUnpaid === 0) ? $invoice->openFreeUnpaidAmount() : 0;
        $hasStripePayment = $invoice->installments->contains(fn (PaymentInstallment $row) => $row->stripeCheckoutSettlements()->where('applied', true)->exists());

        $computeStripeCap = static fn (int $effectiveRefund): ?int => $hasStripePayment
            && ! $withoutStripeRefund
            && $stripeRefundable !== null
            && $effectiveRefund > 0
            && $stripeRefundable < $effectiveRefund
            ? $stripeRefundable
            : null;

        if ($pendingAttempt !== null) {
            $pendingPositions = is_array($pendingAttempt->credited_item_ids)
                ? IssueCreditNote::itemIdsToPositions($invoice, array_values(array_map('intval', $pendingAttempt->credited_item_ids)))
                : null;
            $amount = (int) $pendingAttempt->amount;
            $effectiveRefund = $pendingAttempt->effectiveRefundAmount();
            $pendingFreeOnly = $isOrderCancelled && $effectiveRefund === 0 && $openFreeUnpaid > 0;
            $pendingFullRemainder = ! $isOrderCancelled && $pendingPositions === null;

            return [
                'creditFreeOnly' => $pendingFreeOnly,
                'refundAmount' => $effectiveRefund,
                'creditFullRemainder' => $pendingFullRemainder,
                'positions' => $pendingPositions,
                'amount' => $amount,
                'effectiveRefundAmount' => $effectiveRefund,
                'over' => false,
                'stripeRefundAmount' => $computeStripeCap($effectiveRefund),
            ];
        }

        $hasSettledRetention = ! $isOrderCancelled && $hasMixedVat && IssueCreditNote::hasSettledPlanRetention($invoice, $invoice->creditNotes);
        $unallocatedCreditAmount = (int) $invoice->creditNotes
            ->filter(fn (CreditNote $note) => $note->credited_item_ids === null)
            ->sum('amount');
        $uncreditedGross = collect($grosses)->reduce(
            fn (int $sum, int $gross, int $index) => $sum + (! in_array((int) ($items[$index]->id ?? 0), $creditedIds, true) ? $gross : 0),
            0,
        );
        $hasSelectableWithinCreditable = collect($grosses)->contains(
            fn (int $gross, int $index) => ! in_array((int) ($items[$index]->id ?? 0), $creditedIds, true) && $gross > 0 && $gross <= $creditable,
        );

        $remainderOnly = ! $isOrderCancelled && $hasMixedVat;
        $canCreditFullRemainder = $isOrderCancelled
            ? ($creditable > 0 || $openPartialUnpaid > 0 || $openFreeUnpaid > 0)
            : ($hasMixedVat
                ? ($creditable > 0 && $invoice->paidAmount() === $figures->gross && ! $hasSettledRetention)
                : ($invoice->creditNotes->isNotEmpty()
                    && $creditable > 0
                    && $invoice->paidAmount() === $figures->gross
                    && ($unallocatedCreditAmount > 0 || $uncreditedGross !== $creditable)));

        $creditFreeOnly = $openFreeUnpaid > 0
            && ($creditable <= 0 || (bool) ($payload['credit_free_only'] ?? true));

        // Saving a free-only draft never clobbers the refundable Einbehalt default.
        $hasSavedFreeOnlyZero = ! empty($payload['credit_free_only']) && ((int) ($payload['refund_amount'] ?? 0) === 0);
        $refundAmount = ($hasSavedFreeOnlyZero || ! array_key_exists('refund_amount', $payload) || $payload['refund_amount'] === null)
            ? $creditable
            : max(0, (int) $payload['refund_amount']);

        $creditFullRemainder = $isOrderCancelled
            ? false
            : ($remainderOnly
                ? true
                : ($canCreditFullRemainder
                    ? (array_key_exists('credit_full_remainder', $payload)
                        ? (bool) $payload['credit_full_remainder']
                        : ! $hasSelectableWithinCreditable)
                    : false));

        $resolvedPositions = null;

        if ($creditFreeOnly) {
            $amount = $openFreeUnpaid;
        } elseif ($isOrderCancelled) {
            $amount = $openPartialUnpaid + $refundAmount;
        } elseif ($creditFullRemainder) {
            $amount = $openPartialUnpaid + $creditable;
        } elseif ($draftPositions !== null) {
            $selectedItemIds = [];
            $selectedPos = [];

            foreach ($draftPositions as $pos) {
                $id = (int) $items[$pos - 1]->id;

                if (! in_array($id, $creditedIds, true)) {
                    $selectedItemIds[] = $id;
                    $selectedPos[] = $pos;
                }
            }

            sort($selectedPos);
            $resolvedPositions = $selectedPos;
            $amount = $selectedItemIds === [] ? 0 : InvoiceFigures::forItems($invoice, $selectedItemIds)->gross;
        } else {
            $singleItem = count($grosses) === 1;
            $selectedPos = [];
            $amount = 0;

            foreach ($grosses as $index => $gross) {
                $itemId = (int) ($items[$index]->id ?? 0);

                if (! in_array($itemId, $creditedIds, true) && ($singleItem || ($payload['taken'][$index] ?? true))) {
                    $amount += $gross;
                    $selectedPos[] = $index + 1;
                }
            }

            $resolvedPositions = $selectedPos;
        }

        $effectiveRefundAmount = $creditFreeOnly
            ? 0
            : ($isOrderCancelled ? $refundAmount : $amount);

        $over = $creditFreeOnly
            ? false
            : ($isOrderCancelled
                ? $refundAmount > $creditable
                : (! $creditFullRemainder && $amount > $creditable));

        return [
            'creditFreeOnly' => $creditFreeOnly,
            'refundAmount' => $refundAmount,
            'creditFullRemainder' => $creditFullRemainder,
            'positions' => $resolvedPositions,
            'amount' => $amount,
            'effectiveRefundAmount' => $effectiveRefundAmount,
            'over' => $over,
            'stripeRefundAmount' => $computeStripeCap($effectiveRefundAmount),
        ];
    }

    /** Resolved gross credit amount (cents) matching CreditNote.vue and preview. */
    public function resolvedAmount(): int
    {
        $invoice = $this->invoice;

        if ($invoice === null) {
            return 0;
        }

        return self::resolveState($invoice, $this->payload ?? [])['amount'];
    }
}
