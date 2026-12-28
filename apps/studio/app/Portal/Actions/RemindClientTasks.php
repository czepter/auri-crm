<?php

namespace App\Portal\Actions;

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\Task;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Portal\Notifications\TaskDue;
use App\Portal\Support\ClientAudience;
use App\Support\FibonacciReminderSchedule;
use Throwable;

class RemindClientTasks
{
    public const CEILING_DAYS = 80;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly ClientAudience $clients,
        private readonly IssueClientDeepLink $issueLink,
    ) {}

    /**
     * T-28: the second pass, over the tasks the client owes. One rung behind
     * the studio's — not because anything is in flight, but because the third
     * mail in five days arrives as nagging.
     *
     * Nothing goes out while the portal is closed: the link would land on the
     * closure page.
     */
    public function __invoke(): void
    {
        if ((bool) StudioSettings::current()->portal_maintenance_enabled) {
            return;
        }

        $due = Task::query()
            ->open()
            ->where('audience', TaskAudience::Client)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<=', now()->toDateString())
            ->with('case')
            ->orderBy('due_on')
            ->get()
            ->reject(fn (Task $task) => $task->isBlocked() || $task->case === null || $task->case->isClosed())
            ->filter(fn (Task $task) => FibonacciReminderSchedule::isDue(
                $task->due_on->toImmutable(),
                $task->client_reminders_sent,
                ceilingDays: self::CEILING_DAYS,
            ));

        foreach ($due as $task) {
            $recipients = $this->clients->forCase($task->case);

            if ($recipients->isEmpty()) {
                continue;
            }

            // Counted before the mail leaves: a crash in between costs one
            // reminder, where the other order mails the same client twice.
            $task->forceFill([
                'client_reminders_sent' => FibonacciReminderSchedule::reachedRungs(
                    $task->due_on->toImmutable(),
                    ceilingDays: self::CEILING_DAYS,
                ),
            ])->save();

            try {
                $questionnaire = TaskDue::soleQuestionnaire($task);

                foreach ($recipients as $contact) {
                    $link = $questionnaire === null
                        ? null
                        : ($this->issueLink)($contact, $task->case, DeepLinkTarget::Questionnaire, $questionnaire->public_id);

                    $this->notifications->send($contact, new TaskDue($task, $link));
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
