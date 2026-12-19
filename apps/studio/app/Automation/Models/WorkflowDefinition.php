<?php

namespace App\Automation\Models;

use App\Automation\Enums\WorkflowMode;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowDefinition extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['key', 'name', 'mode', 'source_template_key', 'source_template_version'];

    protected function casts(): array
    {
        return ['mode' => WorkflowMode::class];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(WorkflowVersion::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
