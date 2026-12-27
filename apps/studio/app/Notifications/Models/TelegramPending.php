<?php

namespace App\Notifications\Models;

use App\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message waiting for the next hourly bundle; deleted once sent. */
class TelegramPending extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $table = 'telegram_pending';

    protected $fillable = ['user_id', 'event', 'title', 'line', 'url', 'count'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
