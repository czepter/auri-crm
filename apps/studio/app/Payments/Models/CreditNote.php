<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Documents\Concerns\HasOriginalFile;
use App\Documents\Models\DocumentTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * #409. One Gutschrift against one paid invoice, in minor units — the same
 * convention PaymentInstallment::$amount keeps. Several per invoice are
 * expected: a partial credit note is the normal case, and the sum of them is
 * what IssueCreditNote caps against the amount actually paid.
 *
 * Never negative. The document prints the amount as a deduction; storing it
 * as a negative integer would mean every reader had to remember which sign
 * convention this table chose.
 */
class CreditNote extends Model
{
    use BelongsToTenant;
    use HasOriginalFile;
    use HasPublicId;

    protected $fillable = [
        'invoice_id', 'number', 'issued_at', 'amount',
        'reason', 'intro', 'outro', 'pdf_path', 'template_id', 'stripe_refund_id', 'settlement_key',
        'refund_allocation_unclear',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'immutable_datetime',
            'imported_at' => 'immutable_datetime',
            'refund_allocation_unclear' => 'boolean',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }

    public function isImported(): bool
    {
        return $this->imported_at !== null;
    }

    public function scopeOwn(Builder $query): void
    {
        $query->whereNull('imported_at');
    }

    public function scopeImported(Builder $query): void
    {
        $query->whereNotNull('imported_at');
    }
}
