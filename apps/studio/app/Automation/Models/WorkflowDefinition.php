<?php

namespace App\Automation\Models;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WorkflowDefinition extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['key', 'name', 'mode', 'source_template_key', 'source_template_version', 'consecutive_failures', 'stopped_at', 'stopped_reason'];

    protected $attributes = ['mode' => 'off'];

    protected function casts(): array
    {
        return ['mode' => WorkflowMode::class, 'stopped_at' => 'immutable_datetime'];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(WorkflowVersion::class);
    }

    /** The version new runs start on. */
    public function published(): HasOne
    {
        return $this->hasOne(WorkflowVersion::class)->where('status', WorkflowVersionStatus::Published);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
