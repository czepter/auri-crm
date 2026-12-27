<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Enums\StaffRole;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * A run that failed for good counts once towards its workflow's streak;
 * a run that ends done clears it. The increment and the stop are one SQL
 * statement, so of any number of racing failures exactly the one that
 * reaches the threshold stops the workflow.
 */
class CountWorkflowFailure
{
    public const THRESHOLD = 5;

    public function __construct(
        private readonly StopWorkflowRun $stop,
        private readonly NotificationService $notifications,
    ) {}

    public function failed(WorkflowRun $run): void
    {
        $first = WorkflowRun::query()
            ->whereKey($run->getKey())
            ->where('status', WorkflowRunStatus::Failed)
            ->whereNull('failure_counted_at')
            ->update(['failure_counted_at' => now()]) === 1;

        if (! $first) {
            return;
        }

        $at = now()->format('Y-m-d H:i:s');
        $streak = DB::scalar(
            'update workflow_definitions set consecutive_failures = consecutive_failures + 1,
                stopped_at = case when consecutive_failures + 1 >= ? then ?::timestamp end,
                stopped_reason = case when consecutive_failures + 1 >= ? then ? end
             where id = ? and stopped_at is null
             returning consecutive_failures',
            [self::THRESHOLD, $at, self::THRESHOLD, 'errors', $run->workflow_definition_id],
        );

        if ((int) $streak !== self::THRESHOLD) {
            return;
        }

        $definition = WorkflowDefinition::query()->findOrFail($run->workflow_definition_id);

        $definition->runs()->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])->each(
            fn (WorkflowRun $open) => ($this->stop)($open, WorkflowReason::ErrorStop),
        );

        AuditLogger::record(
            event: 'workflow.stopped_on_errors',
            context: ['failures' => self::THRESHOLD],
            subject: $definition->public_id,
        );

        $notice = new AutomationReminder(
            "Workflow „{$definition->name}“ gestoppt",
            sprintf('„%s“ ist %d Mal in Folge fehlgeschlagen und wurde gestoppt. Unter Workflows lässt er sich fortsetzen.', $definition->name, self::THRESHOLD),
        );

        User::query()->where('role', StaffRole::Admin->value)->get()
            ->each(fn (User $owner) => $this->notifications->send($owner, $notice));
    }

    public function done(WorkflowRun $run): void
    {
        WorkflowDefinition::query()
            ->whereKey($run->workflow_definition_id)
            ->whereNull('stopped_at')
            ->where('consecutive_failures', '>', 0)
            ->update(['consecutive_failures' => 0]);
    }
}
