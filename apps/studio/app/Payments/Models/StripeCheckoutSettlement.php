<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Deduplicates Stripe Checkout sessions across webhook and return redirect per tenant. */
class StripeCheckoutSettlement extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['session_id', 'payment_installment_id', 'payment_intent_id', 'amount', 'applied', 'refunded_amount', 'created_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'applied' => 'boolean',
            'refunded_amount' => 'integer',
        ];
    }
}
