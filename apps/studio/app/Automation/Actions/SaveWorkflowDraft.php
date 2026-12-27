<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use Illuminate\Support\Facades\DB;

/** Edits go to the definition's one draft, opened as the next version number when there is none. */
class SaveWorkflowDraft
{
    /** @param  array<string, mixed>  $graph */
    public function __invoke(WorkflowDefinition $definition, array $graph): WorkflowVersion
    {
        return DB::transaction(function () use ($definition, $graph) {
            WorkflowDefinition::query()->whereKey($definition->getKey())->lockForUpdate()->first();

            $draft = $definition->versions()->where('status', WorkflowVersionStatus::Draft)->first();

            if ($draft !== null) {
                $draft->update(['graph' => $graph, 'validated_at' => null]);

                return $draft;
            }

            return $definition->versions()->create([
                'version' => (int) $definition->versions()->max('version') + 1,
                'status' => WorkflowVersionStatus::Draft,
                'graph' => $graph,
            ]);
        });
    }
}
