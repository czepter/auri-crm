<?php

namespace App\Engagement\Models;

use App\Concerns\BelongsToTenant;
use App\Crm\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageDelivery extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['message_id', 'contact_id', 'delivered_at'];

    protected function casts(): array
    {
        return ['delivered_at' => 'immutable_datetime'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
