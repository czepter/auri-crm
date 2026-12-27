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

    /** What a tab's graph is based on: the draft, else the live version, so a newer publish counts as a change too. */
    public function baseRevision(): ?string
    {
        return ($this->versions()->where('status', WorkflowVersionStatus::Draft)->first() ?? $this->published()->first())?->revision();
    }

    /** Locks the definition for the rest of the transaction; true while it is still at the revision a tab is based on. */
    public function lockAtRevision(?string $revision): bool
    {
        static::query()->whereKey($this->getKey())->lockForUpdate()->first();

        return $this->baseRevision() === $revision;
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
