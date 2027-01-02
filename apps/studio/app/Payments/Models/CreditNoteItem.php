<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What one Gutschrift takes off one position. Written once, at issue. */
class CreditNoteItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['credit_note_id', 'invoice_item_id', 'payment_installment_id', 'amount', 'refund_amount', 'tax_lines'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'refund_amount' => 'integer', 'tax_lines' => 'array'];
    }
}
