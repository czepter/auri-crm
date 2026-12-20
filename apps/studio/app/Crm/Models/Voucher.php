<?php

namespace App\Crm\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** AURIC-203: one voucher per case; the case's contacts are its buyer and the person it was given to. */
class Voucher extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    public const RECIPIENT_ROLE = 'Beschenkt';

    protected $fillable = ['case_id', 'code', 'value_cents', 'buyer_contact_id', 'recipient_contact_id', 'issued_on', 'expires_on', 'redeemed_at'];

    protected function casts(): array
    {
        return [
            'issued_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'redeemed_at' => 'immutable_datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'buyer_contact_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'recipient_contact_id');
    }

    /** Neither redeemed nor past its last day on the studio's calendar. */
    public function isOpen(): bool
    {
        $today = CarbonImmutable::now(StudioSettings::current()->localTimezone())->toDateString();

        return $this->redeemed_at === null && $this->expires_on->toDateString() >= $today;
    }
}
