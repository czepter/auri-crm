<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;

/**
 * Moves a waiting run along one edge of its wait node: `next` after a
 * duration or date, `on_event` or `on_timeout` after an event wait. The tick
 * and the event handler both come through here, so a second wake of the same
 * wait (a doubly delivered event, or an event racing its timeout) finds the
 * run no longer waiting there and does nothing.
 */
class WakeWorkflowRun
{
    public function __construct(private readonly AdvanceWorkflowRun $advance) {}

    public function __invoke(WorkflowRun $run, string $edge = 'next'): bool
    {
        $node = collect($run->version->graph['nodes'])->firstWhere('id', $run->current_node_id);

        $woken = WorkflowRun::query()
            ->whereKey($run->getKey())
            ->where('status', WorkflowRunStatus::Waiting)
            ->where('current_node_id', $node['id'])
            ->update([
                'status' => WorkflowRunStatus::Running,
                'current_node_id' => $node[$edge],
                'wake_at' => null,
                'wait_event' => null,
                'wait_deadline' => null,
            ]) === 1;

        if ($woken) {
            ($this->advance)($run->refresh());
        }

        return $woken;
    }
}
