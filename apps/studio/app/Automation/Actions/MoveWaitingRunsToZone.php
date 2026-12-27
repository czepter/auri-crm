<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;
use Carbon\CarbonImmutable;

/**
 * Keeps every waiting run on the wall-clock time it was planned for when the
 * studio changes its zone: "09:00 the day before the shoot" stays 09:00.
 */
class MoveWaitingRunsToZone
{
    public function __invoke(string $from, string $to): void
    {
        WorkflowRun::query()
            ->where('status', WorkflowRunStatus::Waiting)
            ->where(fn ($query) => $query->where('wake_at', '>', now())->orWhere('wait_deadline', '>', now()))
            ->get()
            ->each(fn (WorkflowRun $run) => $run->update([
                'wake_at' => $this->move($run->wake_at, $from, $to),
                'wait_deadline' => $this->move($run->wait_deadline, $from, $to),
            ]));
    }

    private function move(?CarbonImmutable $at, string $from, string $to): ?CarbonImmutable
    {
        return $at === null || $at->isPast()
            ? $at
            : CarbonImmutable::parse($at->setTimezone($from)->format('Y-m-d H:i:s'), $to)->utc();
    }
}
