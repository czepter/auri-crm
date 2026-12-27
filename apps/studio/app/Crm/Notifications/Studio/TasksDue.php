<?php

namespace App\Crm\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Task;
use App\Notifications\Contracts\BriefedByDefault;
use App\Notifications\Contracts\ReachesTelegram;
use App\Notifications\Data\TelegramMessage;
use App\Notifications\Enums\TelegramEvent;
use Illuminate\Support\Collection;

/**
 * T-19: what is owed today and what was owed earlier. One message per
 * recipient, overdue first — the order is the answer to "where do I start".
 *
 * @param  Collection<int, Task>  $tasks
 */
class TasksDue extends StudioEventNotification implements BriefedByDefault, ReachesTelegram
{
    public function __construct(private readonly Collection $tasks) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [...parent::via($notifiable), 'telegram'];
    }

    public function telegram(): TelegramMessage
    {
        $count = $this->tasks->count();

        return new TelegramMessage(
            TelegramEvent::Tasks,
            $count === 1 ? 'Aufgabe fällig' : TelegramEvent::Tasks->bundled($count),
            $count === 1 ? $this->tasks->first()->summary() : null,
            url($this->url()),
            $count,
        );
    }

    public function title(): string
    {
        return 'Fällige Aufgaben';
    }

    public function body(): string
    {
        return implode(' · ', $this->lines());
    }

    /** @return list<string> */
    public function lines(): array
    {
        $today = now()->startOfDay();

        return $this->tasks
            ->map(fn (Task $task) => $task->due_on->lt($today)
                ? sprintf('%s, seit %d Tagen überfällig', $task->summary(), (int) $task->due_on->diffInDays($today))
                : sprintf('%s, heute fällig', $task->summary()))
            ->values()
            ->all();
    }

    public function url(): string
    {
        return '/uebersicht';
    }

    /* Several projects at once — the scan resolved the recipients per task. */
    public function case(): ?ClientCase
    {
        return null;
    }
}
