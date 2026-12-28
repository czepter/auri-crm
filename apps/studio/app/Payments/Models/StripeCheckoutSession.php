<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Every Checkout Session opened for an installment, so earlier sessions stay traceable after a newer one is created. */
class StripeCheckoutSession extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['session_id', 'payment_installment_id', 'amount', 'expired_at', 'processing_at', 'failed_at', 'created_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expired_at' => 'immutable_datetime',
            'processing_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
        ];
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(PaymentInstallment::class, 'payment_installment_id');
    }
}
