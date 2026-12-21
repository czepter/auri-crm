<?php

namespace App\Automation\Models;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowRun extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    /** Triggers of the lead phase, which booking ends. */
    public const LEAD_EVENTS = ['inquiry_received', 'quote_sent'];

    protected $fillable = [
        'workflow_definition_id',
        'workflow_version_id',
        'case_id',
        'status',
        'current_node_id',
        'wake_at',
        'wait_event',
        'wait_anchor',
        'wait_deadline',
        'dedupe_key',
        'recurring_date_id',
        'occurs_on',
        'occurrence',
    ];

    protected function casts(): array
    {
        return [
            'status' => WorkflowRunStatus::class,
            'occurs_on' => 'immutable_date',
            'wake_at' => 'immutable_datetime',
            'wait_event' => 'array',
            'wait_deadline' => 'immutable_datetime',
            'leased_until' => 'immutable_datetime',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_definition_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'workflow_version_id');
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WorkflowRunLog::class);
    }

    public function isLeadPhase(): bool
    {
        $trigger = collect($this->version->graph['nodes'])->firstWhere('type', 'trigger');

        return in_array($trigger['params']['event'] ?? null, self::LEAD_EVENTS, true);
    }

    /** The idempotency reference of an action node: the same on every retry, unique per studio. */
    public function effectKey(string $nodeId): string
    {
        return "{$this->public_id}:{$nodeId}";
    }

    public function log(
        string $nodeId,
        WorkflowStepResult $result,
        ?WorkflowReason $reason = null,
        ?string $channel = null,
        ?string $effectKey = null,
        ?string $text = null,
        bool $aiUsed = false,
    ): WorkflowRunLog {
        return $this->logs()->create([
            'node_id' => $nodeId,
            'occurred_at' => now(),
            'result' => $result,
            'reason_code' => $reason?->value,
            'reason_text' => $text ?? $reason?->label(),
            'channel' => $channel,
            'effect_key' => $effectKey,
            'version' => $this->version->version,
            'ai_used' => $aiUsed,
        ]);
    }
}
