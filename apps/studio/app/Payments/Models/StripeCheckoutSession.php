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

    protected $fillable = ['session_id', 'payment_installment_id', 'amount', 'created_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
        ];
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(PaymentInstallment::class, 'payment_installment_id');
    }
}
