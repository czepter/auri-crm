<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;

/**
 * Takes a failed run up again at the step where it failed. A failure is
 * logged without an effect key, so the step has no completed log row and runs
 * again, while every step before it keeps its row and is skipped. An
 * interrupted step is not retryable: nobody can tell whether its mail left.
 */
class RetryWorkflowRun
{
    private const RETRYABLE = [WorkflowReason::StepFailed, WorkflowReason::TooManyFailures];

    public function __construct(private readonly AdvanceWorkflowRun $advance) {}

    public static function allows(?string $reasonCode): bool
    {
        return in_array($reasonCode, array_map(fn (WorkflowReason $reason) => $reason->value, self::RETRYABLE), true);
    }

    public function canRetry(WorkflowRun $run): bool
    {
        return $run->status === WorkflowRunStatus::Failed && self::allows(
            $run->logs()->where('result', WorkflowStepResult::Failed)->orderByDesc('id')->value('reason_code'),
        );
    }

    public function __invoke(WorkflowRun $run): bool
    {
        if (! $this->canRetry($run)) {
            return false;
        }

        // wake_at would count the step as late and skip it.
        $resumed = WorkflowRun::query()
            ->whereKey($run->getKey())
            ->where('status', WorkflowRunStatus::Failed)
            ->update([
                'status' => WorkflowRunStatus::Running,
                'failures' => 0,
                'effect_node_id' => null,
                'wake_at' => null,
                'lease_owner' => null,
                'leased_until' => null,
            ]) === 1;

        if ($resumed) {
            ($this->advance)($run->refresh());
        }

        return $resumed;
    }
}
