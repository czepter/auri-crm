<?php

namespace App\Quotes\Screens;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;
use App\Models\StudioSettings;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;

class ReadQuoteReminder
{
    /** @return array{at: string, mode: string}|null */
    public function __invoke(Quote $quote): ?array
    {
        if ($quote->isImported() || $quote->status !== QuoteStatus::Sent || StudioSettings::current()->workflows_paused) {
            return null;
        }

        $runs = WorkflowRun::query()
            ->where('case_id', $quote->case_id)
            ->where('status', WorkflowRunStatus::Waiting)
            ->whereNotNull('wake_at')
            ->with(['definition', 'version'])
            ->orderBy('wake_at')
            ->get();

        foreach ($runs as $run) {
            if ($run->definition->mode === WorkflowMode::Off || $run->definition->stopped_at !== null) {
                continue;
            }

            if (! $this->isQuoteReminderWait($run)) {
                continue;
            }

            return [
                'at' => $run->wake_at->toIso8601String(),
                'mode' => $run->definition->mode->value,
            ];
        }

        return null;
    }

    private function isQuoteReminderWait(WorkflowRun $run): bool
    {
        $nodes = collect($run->version->graph['nodes'] ?? [])->keyBy('id');
        $trigger = $nodes->firstWhere('type', 'trigger');

        if (($trigger['params']['event'] ?? null) !== 'quote_sent') {
            return false;
        }

        $current = $nodes->get($run->current_node_id);

        if ($current === null || ($current['type'] ?? null) !== 'wait') {
            return false;
        }

        $queue = array_values(array_filter([$current['next'] ?? null]));
        $visited = [$run->current_node_id => true];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $node = $nodes->get($id);

            if ($node === null) {
                continue;
            }

            $type = $node['type'] ?? null;

            if ($type === 'action') {
                if (($node['params']['off'] ?? false) !== true && ($node['params']['kind'] ?? null) === 'message') {
                    return true;
                }

                if (($node['params']['off'] ?? false) === true && isset($node['next'])) {
                    $queue[] = $node['next'];
                }

                continue;
            }

            if ($type === 'branch') {
                foreach (['then', 'else'] as $edge) {
                    if (isset($node[$edge])) {
                        $queue[] = $node[$edge];
                    }
                }
            }
        }

        return false;
    }
}
