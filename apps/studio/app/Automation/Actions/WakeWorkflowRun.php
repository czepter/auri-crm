<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;
use Illuminate\Support\Facades\DB;

/**
 * Moves a waiting run along one edge of its wait node: `next` after a
 * duration or date, `on_event` or `on_timeout` after an event wait. A send
 * held back for the studio's send window resumes at its own action. The tick
 * and the event handler both come through here, so a second wake of the same
 * wait (a doubly delivered event, or an event racing its timeout) finds the
 * run no longer waiting there and does nothing.
 */
class WakeWorkflowRun
{
    public function __construct(private readonly AdvanceWorkflowRun $advance) {}

    public function __invoke(WorkflowRun $run, string $edge = 'next'): bool
    {
        $woken = $this->wake($run, $edge);

        if ($woken) {
            ($this->advance)($run->refresh());
        }

        return $woken;
    }

    /** The compare-and-swap alone: the tick runs it under its row lock and advances after commit. */
    public function wake(WorkflowRun $run, string $edge = 'next'): bool
    {
        $node = collect($run->version->graph['nodes'])->firstWhere('id', $run->current_node_id);

        // wake_at stays as the due time of the steps that follow; AdvanceWorkflowRun skips them once late.
        $due = match ($edge) {
            'on_event' => ['wake_at' => null],
            'on_timeout' => ['wake_at' => DB::raw('wait_deadline')],
            default => [],
        };

        return WorkflowRun::query()
            ->whereKey($run->getKey())
            ->where('status', WorkflowRunStatus::Waiting)
            ->where('current_node_id', $node['id'])
            ->update($due + [
                'status' => WorkflowRunStatus::Running,
                'current_node_id' => $node['type'] === 'wait' ? $node[$edge] : $node['id'],
                'wait_event' => null,
                'wait_anchor' => null,
                'wait_deadline' => null,
            ]) === 1;
    }
}
