<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Models\User;
use App\Support\AuditLogger;

class ChangeWorkflowMode
{
    public function __construct(
        private readonly StartYearlyWorkflows $startYearly,
        private readonly RunStudioWorkflows $runStudio,
    ) {}

    /** @param  array<string, mixed>  $context */
    public function __invoke(WorkflowDefinition $definition, WorkflowMode $mode, ?User $actor, array $context = []): void
    {
        $old = $definition->mode;

        if ($old === $mode) {
            return;
        }

        $definition->update(['mode' => $mode]);

        AuditLogger::record(
            event: 'workflow.mode_changed',
            actor: $actor,
            context: ['old' => $old->value, 'new' => $mode->value, ...$context],
            subject: $definition->public_id,
        );

        if ($old === WorkflowMode::Off) {
            ($this->startYearly)();
            ($this->runStudio)();
        }
    }
}
