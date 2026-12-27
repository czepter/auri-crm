<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowsBehind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Wakes every waiting run whose time has come, `<= now` rather than on the
 * minute, so a tick that did not run is caught up by the next one. Rows are
 * claimed with SKIP LOCKED and woken by compare-and-swap, so ticks on
 * several instances share the backlog and never wake a run twice. Runs are
 * advanced after the claim commits: an action marks its effect in its own
 * committed write before it sends.
 */
class TickWorkflowRuns
{
    public const BATCH = 100;

    /** A wake this many seconds after its due time is reported to GlitchTip. */
    public const LAG_ALERT_SECONDS = 600;

    public function __construct(
        private readonly WakeWorkflowRun $wake,
        private readonly AdvanceWorkflowRun $advance,
        private readonly WorkflowAnchors $anchors,
    ) {}

    /** @return array{woken: int, max_delay_seconds: int, open: int, failed: int} */
    public function __invoke(): array
    {
        $woken = 0;
        $maxDelay = 0;

        do {
            $now = now();
            $batch = DB::transaction(fn () => $this->claim($now));

            foreach ($batch as [$run, $due]) {
                $maxDelay = max($maxDelay, (int) $due->diffInSeconds($now));
                ($this->advance)($run->refresh());
            }

            $woken += $batch->count();
        } while ($batch->count() === self::BATCH);

        $metrics = [
            'woken' => $woken,
            'max_delay_seconds' => $maxDelay,
            'open' => WorkflowRun::query()->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])->count(),
            'failed' => WorkflowRun::query()->where('status', WorkflowRunStatus::Failed)->count(),
        ];

        Log::info('workflows.tick', $metrics);

        if ($maxDelay > self::LAG_ALERT_SECONDS) {
            report(new WorkflowsBehind($maxDelay));
        }

        return $metrics;
    }

    /** @return Collection<int, array{WorkflowRun, CarbonImmutable}> the runs woken, each with the time it was due */
    private function claim(CarbonInterface $now): Collection
    {
        return WorkflowRun::query()
            ->where('status', WorkflowRunStatus::Waiting)
            ->where(fn ($query) => $query->where('wake_at', '<=', $now)->orWhere('wait_deadline', '<=', $now))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->lock('for update skip locked')
            ->get()
            ->map(function (WorkflowRun $run) use ($now) {
                $timer = $run->wake_at !== null && $run->wake_at->lessThanOrEqualTo($now);

                if ($timer && $run->wait_anchor === 'installment_due' && $this->postponed($run, $now)) {
                    return null;
                }

                return $this->wake->wake($run, $timer ? 'next' : 'on_timeout')
                    ? [$run, $timer ? $run->wake_at : $run->wait_deadline]
                    : null;
            })
            ->filter()
            ->values();
    }

    /**
     * AURIC-326: a wait timed before its rate had to be invoiced, or whose
     * invoice was cancelled since, asks the anchor again. Without an invoice
     * the run parks until RescheduleWaitingRuns wakes it; an invoice issued
     * after the due date moves the wake to the day it was issued.
     */
    private function postponed(WorkflowRun $run, CarbonInterface $now): bool
    {
        $node = collect($run->version->graph['nodes'])->firstWhere('id', $run->current_node_id);
        $wake = $this->anchors->wake($node['params'], $run->case, $run);

        if ($wake === null && $this->anchors->awaited('installment_due', $run->case)) {
            $run->update(['wake_at' => null]);

            return true;
        }

        if ($wake !== null && $wake->greaterThan($now)) {
            $run->update(['wake_at' => $wake]);

            return true;
        }

        return false;
    }
}
