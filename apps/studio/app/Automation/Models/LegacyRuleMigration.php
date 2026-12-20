<?php

namespace App\Automation\Models;

use App\Automation\Enums\LegacyRuleOutcome;
use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyRuleMigration extends Model
{
    use BelongsToTenant;

    protected $fillable = ['automation_rule_id', 'workflow_definition_id', 'workflow_version_id', 'node_ids', 'outcome', 'note', 'checksum', 'migrated_at'];

    protected function casts(): array
    {
        return [
            'node_ids' => 'array',
            'outcome' => LegacyRuleOutcome::class,
            'migrated_at' => 'immutable_datetime',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_definition_id');
    }
}
