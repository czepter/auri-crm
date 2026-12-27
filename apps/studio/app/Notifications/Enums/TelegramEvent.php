<?php

namespace App\Notifications\Enums;

/** The four occasions the studio can pick for Telegram. */
enum TelegramEvent: string
{
    case Tasks = 'tasks';
    case Drafts = 'drafts';
    case Reply = 'reply';
    case Escalation = 'escalation';

    /** @return array{on: bool, when: string} */
    public function default(): array
    {
        return ['on' => true, 'when' => match ($this) {
            self::Tasks, self::Drafts => 'hourly',
            self::Reply, self::Escalation => 'immediate',
        }];
    }

    public function bundled(int $count): string
    {
        return match ($this) {
            self::Tasks => "{$count} Aufgaben fällig",
            self::Drafts => "{$count} Entwürfe warten",
            self::Reply => "{$count} Kundenantworten",
            self::Escalation => "{$count} Eskalationen",
        };
    }
}
