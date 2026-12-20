<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

/** A switched-off copy with the same published version and draft, still resettable to the same standard. */
class DuplicateWorkflow
{
    public function __invoke(WorkflowDefinition $definition): WorkflowDefinition
    {
        return DB::transaction(function () use ($definition) {
            $copy = WorkflowDefinition::create([
                'key' => 'custom-'.(new Cuid2(12)),
                'name' => "{$definition->name} (Kopie)",
                'mode' => WorkflowMode::Off,
                'source_template_key' => $definition->source_template_key,
                'source_template_version' => $definition->source_template_version,
            ]);

            $definition->versions()
                ->whereIn('status', [WorkflowVersionStatus::Published, WorkflowVersionStatus::Draft])
                ->orderBy('version')
                ->get()
                ->each(fn (WorkflowVersion $version, int $index) => $copy->versions()->create([
                    'version' => $index + 1,
                    ...$version->only(['status', 'graph', 'validated_at', 'published_at']),
                ]));

            return $copy;
        });
    }
}
