<?php

namespace App\Payments\Models;

use App\Concerns\BelongsToTenant;
use App\Models\StudioSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The "Rechnung ansehen" mail's own link. Reusable while it is fresh, because
 * the client comes back from Stripe through the same link, and it opens that
 * one invoice and nothing else: no portal session is ever started from it.
 */
class InvoiceAccessLink extends Model
{
    use BelongsToTenant;

    protected $fillable = ['invoice_id', 'token_hash'];

    protected $hidden = ['token_hash'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isFresh(): bool
    {
        return $this->created_at->addDays((int) StudioSettings::current()->portal_invoice_link_days)->isFuture();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The URL a mail carries; only the hash is stored. */
    public static function issue(Invoice $invoice): string
    {
        $token = bin2hex(random_bytes(32));

        static::create(['invoice_id' => $invoice->id, 'token_hash' => static::hash($token)]);

        return rtrim((string) config('portal.url'), '/')."/rechnung/{$token}";
    }
}
