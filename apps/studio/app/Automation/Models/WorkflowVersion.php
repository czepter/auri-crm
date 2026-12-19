<?php

namespace App\Automation\Models;

use App\Automation\Enums\WorkflowVersionStatus;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A published version is frozen by the workflow_versions_freeze_published
 * trigger; only its move to archived passes.
 */
class WorkflowVersion extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['workflow_definition_id', 'version', 'status', 'graph', 'validated_at', 'published_at'];

    protected function casts(): array
    {
        return [
            'status' => WorkflowVersionStatus::class,
            'graph' => 'array',
            'validated_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_definition_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
