<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;

/**
 * The reply stop (AURIC-141): a customer's reply ends the follow-ups of a
 * run at once. Only messages marked stop_on_reply are follow-ups; an
 * information mail with a fixed date still goes out after a reply. So a run
 * ends here only when every customer message still ahead of it is a
 * follow-up. A run with an information mail ahead walks on, and
 * AdvanceWorkflowRun stops each follow-up it reaches. A run waiting for the
 * reply itself is woken by it instead.
 */
class StopFollowUps
{
    private const EDGES = ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice'];

    public function __construct(private readonly StopWorkflowRun $stop) {}

    public function __invoke(WorkflowRun $run, WorkflowReason $reason): bool
    {
        if ($run->status === WorkflowRunStatus::Waiting && ($run->wait_event['event'] ?? null) === 'customer_replied') {
            return false;
        }

        $messages = $this->messagesAhead($run);

        if ($messages === [] || in_array(false, array_map(fn (array $node) => $node['params']['stop_on_reply'] ?? false, $messages), true)) {
            return false;
        }

        return ($this->stop)($run, $reason);
    }

    /** @return list<array<string, mixed>> the customer messages reachable from where the run stands, its own node included */
    private function messagesAhead(WorkflowRun $run): array
    {
        $nodes = collect($run->version->graph['nodes'])->keyBy('id');
        $queue = [$run->current_node_id];
        $messages = [];
        $seen = [];

        while (($id = array_shift($queue)) !== null) {
            $node = $nodes->get($id);

            if ($node === null || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            if ($node['type'] === 'action' && in_array($node['params']['kind'], ['message', 'manual_send'], true)) {
                $messages[] = $node;
            }

            foreach (self::EDGES as $edge) {
                if (isset($node[$edge])) {
                    $queue[] = $node[$edge];
                }
            }
        }

        return $messages;
    }
}
