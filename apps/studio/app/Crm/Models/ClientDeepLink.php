<?php

namespace App\Crm\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Enums\DeepLinkTarget;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reusable link into one place of the client portal, sent in a mail. Unlike
 * a ClientAccess it is not spent on use: the mail stays in the inbox and is
 * opened again over weeks.
 */
class ClientDeepLink extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    public const VALID_FOR_DAYS = 30;

    public const QUOTE_GRACE_DAYS = 7;

    public const QUOTE_MAX_DAYS = 60;

    protected $fillable = ['contact_id', 'case_id', 'target', 'target_id', 'token_hash', 'email_hash', 'expires_at'];

    protected $hidden = ['token_hash', 'email_hash'];

    protected function casts(): array
    {
        return [
            'target' => DeepLinkTarget::class,
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function emailHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    public static function forToken(string $token): ?self
    {
        return static::query()->where('token_hash', self::hash($token))->first();
    }

    public function isUsable(): bool
    {
        return $this->expires_at->isFuture() && $this->isStillAddressed();
    }

    /** An invoice link opens the invoice without a sign-in for a few days only; after that the sign-in comes first. */
    public function isInvoiceLinkTooOld(): bool
    {
        return $this->target === DeepLinkTarget::Invoice
            && $this->created_at->addDays(StudioSettings::current()->portal_invoice_link_days)->isPast();
    }

    /** Only a link that ran out by time renews; a revoked or re-addressed one never does. */
    public function isRenewable(): bool
    {
        return $this->expires_at->isPast() && $this->isStillAddressed();
    }

    /** Everything but the clock: not revoked, contact still allowed in and on the project, still the address it was sent to. */
    public function isStillAddressed(): bool
    {
        $contact = $this->contact;

        return $this->revoked_at === null
            && $contact !== null
            && $contact->portal_access_revoked_at === null
            && filled($contact->email)
            && hash_equals($this->email_hash, self::emailHash($contact->email))
            && $contact->cases()->whereKey($this->case_id)->exists();
    }

    public static function expiryFor(DeepLinkTarget $target, ClientCase $case): CarbonImmutable
    {
        $default = CarbonImmutable::now()->addDays(self::VALID_FOR_DAYS);

        if ($target !== DeepLinkTarget::Quote) {
            return $default;
        }

        $validUntil = $case->latestQuote()->first()?->valid_until;

        if ($validUntil === null) {
            return $default;
        }

        $expiry = CarbonImmutable::parse($validUntil)->endOfDay()->addDays(self::QUOTE_GRACE_DAYS);
        $expiry = $expiry->min(CarbonImmutable::now()->addDays(self::QUOTE_MAX_DAYS));

        // ponytail: a renewal of a long-expired quote link still has to live a few days.
        return $expiry->isFuture() ? $expiry : CarbonImmutable::now()->addDays(self::QUOTE_GRACE_DAYS);
    }
}
