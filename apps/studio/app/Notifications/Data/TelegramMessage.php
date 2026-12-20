<?php

namespace App\Notifications\Data;

use App\Notifications\Enums\TelegramEvent;

/** Occasion, name and link; never what a customer wrote. */
final readonly class TelegramMessage
{
    public function __construct(
        public TelegramEvent $event,
        public string $title,
        public ?string $line,
        public string $url,
        public int $count = 1,
    ) {}

    public function html(): string
    {
        return implode("\n", array_filter([
            '<b>'.e($this->title).'</b>',
            $this->line === null ? null : e($this->line),
            self::link($this->url),
        ]));
    }

    public static function link(string $url): string
    {
        return '<a href="'.e($url).'">In Auri öffnen</a>';
    }
}
