<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowConditions;
use App\Crm\Models\Task;
use App\Engagement\Actions\CloseSettledThreads;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use Throwable;

/**
 * Hands one outbox event to the engine: it wakes the runs of its case
 * waiting for it, starts a run of every published workflow it triggers,
 * stops every open run when the case closed, and ends follow-ups on a reply.
 *
 * Safe to repeat. A run's dedupe_key is the event id, and a wake or stop is
 * a compare-and-swap, so an event delivered again after a crash starts,
 * wakes and stops nothing twice. A started run whose first advance never
 * came is picked up by RecoverWorkflowRuns.
 */
class DeliverWorkflowEvent
{
    public function __construct(
        private readonly AdvanceWorkflowRun $advance,
        private readonly WakeWorkflowRun $wake,
        private readonly StopWorkflowRun $stop,
        private readonly StopFollowUps $stopFollowUps,
        private readonly WorkflowConditions $conditions,
        private readonly CloseSettledThreads $closeThreads,
        private readonly CountWorkflowFailure $failures,
    ) {}

    public function __invoke(WorkflowEvent $event): void
    {
        if ($event->type === WorkflowEventType::CaseClosed) {
            $this->openRuns($event)->each(fn (WorkflowRun $run) => ($this->stop)($run, WorkflowReason::CaseClosed));
        } else {
            if ($event->type->isReply()) {
                $reason = WorkflowReason::forReply($event->type);
                $this->openRuns($event)
                    ->filter(fn (WorkflowRun $run) => $run->created_at->lte($event->occurred_at))
                    ->each(function (WorkflowRun $run) use ($reason) {
                        ($this->stopFollowUps)($run, $reason);
                    });

                WorkflowDraft::query()
                    ->where('case_id', $event->case_id)
                    ->where('status', 'open')
                    ->whereNull('stale_at')
                    ->where('created_at', '<=', $event->occurred_at)
                    ->update(['stale_at' => now(), 'stale_reason' => $reason]);
            }

            if ($event->type === WorkflowEventType::CaseSettled) {
                ($this->closeThreads)($event->case_id, $event->occurred_at);

                // A run waiting for the studio's answer (AURIC-147, Vorlage 9) has nothing left to ask once the matter is settled.
                $this->openRuns($event)
                    ->filter(fn (WorkflowRun $run) => $run->status === WorkflowRunStatus::Waiting
                        && ($run->wait_event['event'] ?? null) === WorkflowEventType::StudioReplied->value
                        && $run->created_at->lte($event->occurred_at))
                    ->each(fn (WorkflowRun $run) => ($this->stop)($run, WorkflowReason::CaseSettled));
            }

            if ($event->type === WorkflowEventType::CaseBooked) {
                $this->openRuns($event)
                    ->filter(fn (WorkflowRun $run) => $run->isLeadPhase() && $run->created_at->lte($event->occurred_at))
                    ->each(fn (WorkflowRun $run) => ($this->stop)($run, WorkflowReason::CaseBooked));
            }

            if ($event->type === WorkflowEventType::TaskCompleted) {
                $this->sentByHand($event);
            }

            // Before starting: a run this event starts must not be woken by it.
            $this->wakeWaiting($event);
            $this->start($event);
        }

        $event->forceFill(['dispatched_at' => now()])->save();
    }

    /** AURIC-153: ticking off a send-by-hand task is the send, logged once per step however often the task is reopened. */
    private function sentByHand(WorkflowEvent $event): void
    {
        $task = Task::query()->where('public_id', $event->payload['task'] ?? null)->whereNotNull('send_channel')->first();
        $run = $task === null ? null : WorkflowRun::find($task->workflow_run_id);

        if ($run === null || WorkflowRunLog::query()->where('effect_key', $run->effectKey($task->workflow_node_id).':manual')->exists()) {
            return;
        }

        $run->log($task->workflow_node_id, WorkflowStepResult::Sent, channel: $task->send_channel, effectKey: $run->effectKey($task->workflow_node_id).':manual', text: 'Von Hand gesendet');
    }

    private function openRuns(WorkflowEvent $event)
    {
        return WorkflowRun::query()
            ->where('case_id', $event->case_id)
            ->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])
            ->get();
    }

    /** A wait counts only events that happened after it began. */
    private function wakeWaiting(WorkflowEvent $event): void
    {
        WorkflowRun::query()
            ->where('case_id', $event->case_id)
            ->where('status', WorkflowRunStatus::Waiting)
            ->where('wait_event->event', $event->type->waitEvent())
            ->whereRaw("(wait_event->>'since')::timestamptz <= ?", [$event->occurred_at])
            ->get()
            ->each(fn (WorkflowRun $run) => ($this->wake)($run, 'on_event'));
    }

    private function start(WorkflowEvent $event): void
    {
        $case = $event->case;

        if ($case->isClosed()) {
            return;
        }

        $trigger = json_encode([['type' => 'trigger', 'params' => ['kind' => 'event', 'event' => $event->type->value]]]);

        $versions = WorkflowVersion::query()
            ->where('status', WorkflowVersionStatus::Published)
            ->whereRaw("graph->'nodes' @> ?::jsonb", [$trigger])
            ->whereHas('definition', fn ($query) => $query->where('mode', '!=', WorkflowMode::Off)->whereNull('stopped_at'))
            ->orderByDesc('version')
            ->get()
            ->unique('workflow_definition_id');

        foreach ($versions as $version) {
            $node = null;
            $run = null;

            try {
                $node = collect($version->graph['nodes'] ?? [])->firstWhere('type', 'trigger');
                $params = is_array($node['params'] ?? null) || ($node['params'] ?? null) instanceof \stdClass
                    ? (array) $node['params']
                    : [];

                // A filter that cannot be answered starts nothing, the same way a branch stops instead of guessing.
                if ($this->conditions->holds('all', $params['filters'], $case) !== true) {
                    continue;
                }

                $run = WorkflowRun::query()->createOrFirst(
                    [
                        'workflow_definition_id' => $version->workflow_definition_id,
                        'case_id' => $case->id,
                        'dedupe_key' => $event->public_id,
                    ],
                    [
                        'workflow_version_id' => $version->id,
                        'status' => WorkflowRunStatus::Running,
                        'current_node_id' => $node['id'],
                    ],
                );

                if ($run->wasRecentlyCreated) {
                    ($this->advance)($run);
                }
            } catch (Throwable $e) {
                report($e);

                $nodeId = is_array($node) && is_string($node['id'] ?? null) && $node['id'] !== ''
                    ? $node['id']
                    : 'trigger';

                $run ??= WorkflowRun::query()->createOrFirst(
                    [
                        'workflow_definition_id' => $version->workflow_definition_id,
                        'case_id' => $case->id,
                        'dedupe_key' => $event->public_id,
                    ],
                    [
                        'workflow_version_id' => $version->id,
                        'status' => WorkflowRunStatus::Failed,
                        'current_node_id' => $nodeId,
                    ],
                );

                if ($run->status !== WorkflowRunStatus::Failed) {
                    $run->update([
                        'status' => WorkflowRunStatus::Failed,
                        'effect_node_id' => null,
                        'lease_owner' => null,
                        'leased_until' => null,
                    ]);
                }

                if (! $run->logs()->where('result', WorkflowStepResult::Failed)->exists()) {
                    $run->log($run->current_node_id ?: $nodeId, WorkflowStepResult::Failed, WorkflowReason::StepFailed);
                }

                $this->failures->failed($run);
            }
        }
    }
}
