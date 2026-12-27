<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowRun;
use Illuminate\Support\Facades\DB;

/**
 * Ends an open run from outside: the customer replied, unsubscribed, or the
 * case closed. A worker holding the run's lease loses its next
 * compare-and-swap and moves it no further.
 */
class StopWorkflowRun
{
    public function __invoke(WorkflowRun $run, WorkflowReason $reason): bool
    {
        return DB::transaction(function () use ($run, $reason) {
            $stopped = WorkflowRun::query()
                ->whereKey($run->getKey())
                ->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])
                ->update([
                    'status' => WorkflowRunStatus::Stopped,
                    'wake_at' => null,
                    'wait_event' => null,
                    'wait_anchor' => null,
                    'wait_deadline' => null,
                ]) === 1;

            if ($stopped) {
                $run->log($run->current_node_id, WorkflowStepResult::Stopped, $reason);
            }

            return $stopped;
        });
    }
}
