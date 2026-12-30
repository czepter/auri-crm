<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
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

    /** Resolved gross credit amount (cents) matching CreditNote.vue and preview. */
    public function resolvedAmount(): int
    {
        $invoice = $this->invoice;

        if ($invoice === null) {
            return 0;
        }

        $invoice->loadMissing(['items.installment', 'installments.plan', 'creditNotes', 'case.primaryShoot']);
        $payload = $this->payload ?? [];

        $creditedIds = $invoice->creditNotes
            ->flatMap(fn (CreditNote $note) => is_array($note->credited_item_ids) ? $note->credited_item_ids : [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();
        $items = $invoice->items->values();
        $draftPositions = is_array($payload['positions'] ?? null)
            ? array_values(array_filter(array_map('intval', $payload['positions']), fn (int $pos) => $pos >= 1 && $pos <= $items->count()))
            : null;

        $hasMixedVat = count(InvoiceFigures::forInvoice($invoice)->rates) > 1;
        $isOrderCancelled = $invoice->isOrderCancelled();
        $openPartialUnpaid = $isOrderCancelled ? $invoice->openPartialPlanUnpaidAmount() : 0;

        if ($isOrderCancelled && ! empty($payload['credit_free_only'])) {
            return $invoice->openFreeUnpaidAmount();
        }

        if ($isOrderCancelled && isset($payload['refund_amount'])) {
            return $openPartialUnpaid + max(0, (int) $payload['refund_amount']);
        }

        if ($hasMixedVat || ! empty($payload['credit_full_remainder'])) {
            return $openPartialUnpaid + $invoice->refundableAmount();
        }

        if ($draftPositions !== null) {
            $draftItemIds = collect($draftPositions)
                ->map(fn (int $pos) => (int) $items[$pos - 1]->id)
                ->reject(fn (int $id) => in_array($id, $creditedIds, true))
                ->unique()
                ->values()
                ->all();

            return $draftItemIds === [] ? 0 : InvoiceFigures::forItems($invoice, $draftItemIds)->gross;
        }

        $grosses = InvoiceDetailData::itemGrosses($invoice);
        $singleItem = count($grosses) === 1;

        return collect($grosses)->reduce(
            fn (int $sum, int $gross, int $index) => $sum + (! in_array((int) ($items[$index]->id ?? 0), $creditedIds, true) && ($singleItem || ($payload['taken'][$index] ?? true)) ? $gross : 0),
            0,
        );
    }
}
