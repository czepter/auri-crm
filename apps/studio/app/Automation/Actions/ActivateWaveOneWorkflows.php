<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\WorkflowTemplates;

/**
 * AURIC-146: Anfrage, Nach dem Shooting and Zahlungen in Entwurf, never
 * Automatic. A copy still on the version it was seeded with takes the current
 * standard first; a copy the studio edited stays as it is.
 */
class ActivateWaveOneWorkflows
{
    public const KEYS = ['anfrage', 'nach-dem-shooting', 'zahlungen'];

    public function __construct(
        private readonly SeedWorkflowTemplates $seed,
        private readonly WorkflowTemplates $templates,
        private readonly ResetWorkflowToTemplate $reset,
        private readonly PublishWorkflowVersion $publish,
        private readonly ChangeWorkflowMode $changeMode,
    ) {}

    /** @return array<string, array{updated: bool, activated: bool}> */
    public function __invoke(): array
    {
        ($this->seed)();

        $changes = [];

        foreach (self::KEYS as $key) {
            $definition = WorkflowDefinition::query()->where('key', $key)->with('published')->firstOrFail();
            $updated = $this->untouched($definition) && $definition->source_template_version < $this->templates->find($key)['version'];

            if ($updated) {
                ($this->reset)($definition);
                ($this->publish)($definition);
            }

            $activated = $definition->mode !== WorkflowMode::Draft;
            ($this->changeMode)($definition, WorkflowMode::Draft, null, ['source' => 'workflows:activate-wave-1']);

            $changes[$key] = ['updated' => $updated, 'activated' => $activated];
        }

        return $changes;
    }

    private function untouched(WorkflowDefinition $definition): bool
    {
        return $definition->published?->version === 1 && $definition->versions()->count() === 1;
    }
}
