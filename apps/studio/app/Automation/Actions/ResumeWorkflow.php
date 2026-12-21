<?php

namespace App\Automation\Actions;

use App\Automation\Models\WorkflowDefinition;
use App\Models\User;
use App\Support\AuditLogger;

/** Lifts an error stop. Runs the stop ended stay ended; the next event starts a new run. */
class ResumeWorkflow
{
    public function __invoke(WorkflowDefinition $definition, ?User $actor): void
    {
        if ($definition->stopped_at === null) {
            return;
        }

        $definition->update(['stopped_at' => null, 'stopped_reason' => null, 'consecutive_failures' => 0]);

        AuditLogger::record(event: 'workflow.resumed', actor: $actor, subject: $definition->public_id);
    }
}
