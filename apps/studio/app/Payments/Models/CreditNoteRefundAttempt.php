<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Durable intent and per-settlement refund ledger for IssueCreditNote. */
class CreditNoteRefundAttempt extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'request_token',
        'invoice_id',
        'credit_note_id',
        'refund_installment_id',
        'amount',
        'refund_amount',
        'credited_item_ids',
        'status',
        'steps',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'refund_amount' => 'integer',
            'credited_item_ids' => 'array',
            'steps' => 'array',
        ];
    }

    public function effectiveRefundAmount(): int
    {
        return (int) ($this->refund_amount ?? $this->amount);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }
}
