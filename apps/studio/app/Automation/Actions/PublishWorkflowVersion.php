<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowGraphCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Freezes the draft as the published version and archives the one before.
 * Runs keep their pinned version; only runs started afterwards take the new
 * one. Archived versions no run points at any more are deleted here.
 */
class PublishWorkflowVersion
{
    public function __construct(private readonly WorkflowGraphCheck $check) {}

    public function __invoke(WorkflowDefinition $definition): WorkflowVersion
    {
        return DB::transaction(function () use ($definition) {
            WorkflowDefinition::query()->whereKey($definition->getKey())->lockForUpdate()->first();

            $draft = $definition->versions()->where('status', WorkflowVersionStatus::Draft)->first();

            if ($draft === null) {
                throw ValidationException::withMessages(['version' => 'Kein Entwurf vorhanden.']);
            }

            $errors = $this->check->errors($draft->graph);

            if ($errors !== []) {
                throw ValidationException::withMessages(['graph' => array_column($errors, 'message')]);
            }

            $definition->versions()
                ->where('status', WorkflowVersionStatus::Published)
                ->update(['status' => WorkflowVersionStatus::Archived]);

            $draft->update([
                'status' => WorkflowVersionStatus::Published,
                'validated_at' => now(),
                'published_at' => now(),
            ]);

            $definition->versions()
                ->where('status', WorkflowVersionStatus::Archived)
                ->whereDoesntHave('runs')
                ->delete();

            return $draft;
        });
    }
}
