<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowAnchors;
use App\Crm\Models\ClientCase;
use App\Models\StudioSettings;
use Illuminate\Support\Facades\DB;

/**
 * Moves the wake_at of runs waiting on a date that just changed. Only the
 * current wait node is recomputed, so no step already executed runs again;
 * a new time in the past wakes the run at once and the late grace skips
 * what is overdue.
 */
class RescheduleWaitingRuns
{
    public function __construct(private readonly WorkflowAnchors $anchors) {}

    public function __invoke(ClientCase $case, string $anchor): void
    {
        $zone = StudioSettings::current()->localTimezone();

        WorkflowRun::query()
            ->where('case_id', $case->id)
            ->where('status', WorkflowRunStatus::Waiting)
            ->where('wait_anchor', $anchor)
            ->get()
            ->each(function (WorkflowRun $run) use ($case, $zone) {
                $node = collect($run->version->graph['nodes'])->firstWhere('id', $run->current_node_id);
                $wake = $node === null ? null : $this->anchors->wake($node['params'], $case, $run);

                // No date right now (no sent quote between two revisions) keeps the old time.
                if ($wake === null || ($run->wake_at !== null && $wake->equalTo($run->wake_at))) {
                    return;
                }

                DB::transaction(function () use ($run, $node, $wake, $zone) {
                    $moved = WorkflowRun::query()
                        ->whereKey($run->getKey())
                        ->where('status', WorkflowRunStatus::Waiting)
                        ->where('current_node_id', $node['id'])
                        ->where('wake_at', $run->wake_at)
                        ->update(['wake_at' => $wake]) === 1;

                    if ($moved) {
                        $from = $run->wake_at?->setTimezone($zone)->format('d.m.Y H:i');
                        $to = $wake->setTimezone($zone)->format('d.m.Y H:i');
                        $run->log($node['id'], WorkflowStepResult::Rescheduled, WorkflowReason::Rescheduled, text: $from === null
                            ? __('automation.scheduled_at', ['to' => $to])
                            : "Neu terminiert von {$from} auf {$to}");
                    }
                });
            });

        WorkflowDraft::query()
            ->where('case_id', $case->id)
            ->where('status', 'open')
            ->whereNull('stale_at')
            ->update(['stale_at' => now(), 'stale_reason' => WorkflowReason::Rescheduled]);
    }
}
