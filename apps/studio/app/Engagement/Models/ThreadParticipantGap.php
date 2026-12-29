<?php

namespace App\Engagement\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ThreadParticipantGap extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = [
        'thread_participant_id',
        'started_at',
        'after_message_id',
        'ended_at',
        'until_message_id',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'after_message_id' => 'integer',
            'until_message_id' => 'integer',
        ];
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(ThreadParticipant::class, 'thread_participant_id');
    }
}
