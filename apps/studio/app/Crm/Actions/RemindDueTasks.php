<?php

namespace App\Crm\Actions;

use App\Crm\Enums\TaskAudience;
use App\Crm\Models\Task;
use App\Crm\Notifications\Studio\TasksDue;
use App\Crm\Support\StudioAudience;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Support\FibonacciReminderSchedule;
use Illuminate\Support\Collection;
use Throwable;

/**
 * T-19: the daily pass over what the studio owes itself.
 *
 * One rung before the sequence: the due date itself. The ladder counts days
 * of lateness, and a task due today is due today — after that 3, 5, 8, 13,
 * 21 days past due_on, the same ladder the inquiries climb.
 *
 * Blocked tasks stay out. `depends_on_task_id` pointing at something still
 * open means this one cannot be done, and a reminder to do it asks for
 * something impossible.
 *
 * The client's tasks are Portal\Actions\RemindClientTasks, run by the same
 * command.
 */
class RemindDueTasks
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly StudioAudience $audience,
    ) {}

    /** @return int recipients notified */
    public function __invoke(): int
    {
        $due = self::dueToday();

        if ($due->isEmpty()) {
            return 0;
        }

        // Atomically claim each rung before mailing so overlapping runs or a mid-run failure never resend.
        $claimed = $due->filter(function (Task $task) {
            $nextRung = self::rungs($task);

            return Task::query()
                ->whereKey($task->id)
                ->where('reminders_sent', '<', $nextRung)
                ->update(['reminders_sent' => $nextRung]) > 0;
        })->values();

        if ($claimed->isEmpty()) {
            return 0;
        }

        $recipients = $this->group($claimed);
        $sent = 0;

        foreach ($recipients as [$user, $tasks]) {
            try {
                $this->notifications->send($user, new TasksDue($tasks));
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /**
     * The open, unblocked, internal tasks whose ladder has reached a rung
     * their counter has not. Also what the morning briefing (T-23) lists,
     * which is why it is public and static rather than folded into the loop.
     *
     * @return Collection<int, Task>
     */
    public static function dueToday(): Collection
    {
        return Task::query()
            ->open()
            ->where('audience', TaskAudience::Internal)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<=', now()->toDateString())
            ->with(['case', 'contact', 'assignee', 'dependsOn'])
            // Overdue first, then today's — the order the mail is read in.
            ->orderBy('due_on')
            ->get()
            ->reject(fn (Task $task) => $task->isBlocked())
            ->filter(fn (Task $task) => self::rungs($task) > $task->reminders_sent)
            ->values();
    }

    /** The due day itself, plus every Fibonacci day of lateness since. */
    private static function rungs(Task $task): int
    {
        return 1 + FibonacciReminderSchedule::reachedRungs($task->due_on->toImmutable());
    }

    /**
     * @param  Collection<int, Task>  $due
     * @return array<int, array{0: User, 1: Collection<int, Task>}>
     */
    private function group(Collection $due): array
    {
        $recipients = [];

        foreach ($due as $task) {
            foreach ($this->audience->forTask($task) as $user) {
                $recipients[$user->id] ??= [$user, collect()];
                $recipients[$user->id][1]->push($task);
            }
        }

        return array_values($recipients);
    }
}
