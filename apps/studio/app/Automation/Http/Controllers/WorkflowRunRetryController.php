<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\RetryWorkflowRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;

class WorkflowRunRetryController extends Controller
{
    public function __invoke(WorkflowDefinition $workflowDefinition, WorkflowRun $run, RetryWorkflowRun $retry): RedirectResponse
    {
        $actor = auth('staff')->user();

        abort_unless($actor?->role === StaffRole::Admin, 404);
        abort_unless($run->workflow_definition_id === $workflowDefinition->id, 404);
        abort_unless($retry($run), 422);

        AuditLogger::record(event: 'workflow.run_retried', actor: $actor, context: ['run' => $run->public_id], subject: $workflowDefinition->public_id);

        return back();
    }
}
