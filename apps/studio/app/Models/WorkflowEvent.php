<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Enums\WorkflowEventType;
use App\Support\SilentWrite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An outbox row of the workflow engine. In the kernel so every module can
 * record one; App\Automation delivers it. public_id is the event id a run's
 * dedupe_key carries, so an event delivered twice starts no second run.
 */
class WorkflowEvent extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['case_id', 'type', 'payload', 'occurred_at'];

    protected function casts(): array
    {
        return [
            'type' => WorkflowEventType::class,
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }

    /**
     * Call inside the transaction of the change it reports: a rollback then
     * takes the event with it. A backfill reports nothing, since nobody in
     * it is waiting for a mail.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function record(WorkflowEventType $type, int $caseId, array $payload = []): void
    {
        if (SilentWrite::active()) {
            return;
        }

        static::create(['case_id' => $caseId, 'type' => $type, 'payload' => $payload, 'occurred_at' => now()]);
    }
}
