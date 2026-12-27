<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\RetryWorkflowRun;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-244: the runs of one workflow, newest first. */
class WorkflowRunsController extends Controller
{
    public function __invoke(WorkflowDefinition $workflowDefinition): Response
    {
        abort_unless(auth('staff')->user()?->role === StaffRole::Admin, 404);

        $runs = WorkflowRun::query()
            ->where('workflow_definition_id', $workflowDefinition->id)
            ->with(['case', 'version'])
            ->latest('updated_at')
            ->latest('id')
            ->limit(200)
            ->get();

        // The latest failure per run: a later one replaces an earlier one under the same key.
        $reasons = WorkflowRunLog::query()
            ->whereIn('workflow_run_id', $runs->where('status', WorkflowRunStatus::Failed)->modelKeys())
            ->where('result', WorkflowStepResult::Failed)
            ->orderBy('id')
            ->pluck('reason_code', 'workflow_run_id');

        return Inertia::render('Settings/WorkflowRuns', [
            'workflow' => ['id' => $workflowDefinition->public_id, 'name' => $workflowDefinition->name],
            'timezone' => StudioSettings::current()->localTimezone(),
            'runs' => $runs
                ->map(fn (WorkflowRun $run) => [
                    'id' => $run->public_id,
                    'case' => $run->case === null ? null : ['id' => $run->case->public_id, 'name' => $run->case->name],
                    'status' => $run->status->value,
                    'at' => $run->updated_at->toIso8601String(),
                    'version' => $run->version->version,
                    'retryable' => $run->status === WorkflowRunStatus::Failed && RetryWorkflowRun::allows($reasons->get($run->id)),
                ])
                ->all(),
        ]);
    }
}
