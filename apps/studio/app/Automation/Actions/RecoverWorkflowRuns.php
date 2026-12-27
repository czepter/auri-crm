<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;

/**
 * Picks up running runs nobody holds: a worker that crashed, a step that
 * asked to be retried, or a run whose first advance never came.
 */
class RecoverWorkflowRuns
{
    public function __construct(private readonly AdvanceWorkflowRun $advance) {}

    public function __invoke(): int
    {
        $runs = WorkflowRun::query()
            ->where('status', WorkflowRunStatus::Running)
            ->where(fn ($query) => $query->whereNull('leased_until')->orWhere('leased_until', '<', now()))
            ->get();

        $runs->each(fn (WorkflowRun $run) => ($this->advance)($run));

        return $runs->count();
    }
}
