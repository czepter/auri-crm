<?php

namespace App\Automation\Models;

use App\Automation\Casts\WorkflowGraph;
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

    protected $fillable = ['workflow_definition_id', 'version', 'status', 'graph', 'validated_at', 'published_at', 'source_template_version', 'restored_from'];

    protected function casts(): array
    {
        return [
            'status' => WorkflowVersionStatus::class,
            'graph' => WorkflowGraph::class,
            'validated_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_definition_id');
    }

    /** What a save's expected_revision is compared against: changes with every save that changes the graph. */
    public function revision(): string
    {
        return substr(hash('sha256', $this->version.json_encode($this->graph)), 0, 16);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
