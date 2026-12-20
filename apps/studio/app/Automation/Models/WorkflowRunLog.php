<?php

namespace App\Automation\Models;

use App\Automation\Enums\WorkflowStepResult;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class WorkflowRunLog extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $fillable = [
        'workflow_run_id',
        'node_id',
        'occurred_at',
        'result',
        'reason_code',
        'reason_text',
        'channel',
        'effect_key',
        'version',
        'ai_used',
    ];

    protected function casts(): array
    {
        return [
            'result' => WorkflowStepResult::class,
            'ai_used' => 'boolean',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Workflow run log entries are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Workflow run log entries are append-only.'));
    }
}
