<?php

namespace App\Automation\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowDraft extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = [
        'workflow_run_id',
        'case_id',
        'node_id',
        'effect_key',
        'channel',
        'subject',
        'body',
        'contact_ids',
        'missing',
        'status',
    ];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['contact_ids' => 'array', 'missing' => 'array', 'stale_at' => 'immutable_datetime'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }
}
