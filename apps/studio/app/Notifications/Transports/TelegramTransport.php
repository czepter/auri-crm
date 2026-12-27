<?php

namespace App\Notifications\Transports;

use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Contracts\ReachesTelegram;
use App\Notifications\Contracts\Transport;
use App\Notifications\Jobs\SendTelegramMessage;
use App\Notifications\Models\TelegramPending;
use App\Notifications\Support\TelegramClient;
use Illuminate\Notifications\Notification;

/**
 * Staff only: a Contact has no chat to link and Telegram is never a way to
 * reach a customer. Whether the occasion is on and how it is delivered is the
 * studio's choice (StudioSettings::telegramEvent()); whether this person wants
 * it is the preference NotificationService has already checked.
 */
class TelegramTransport implements Transport
{
    public function __construct(private readonly TelegramClient $client) {}

    public function channel(): string
    {
        return 'telegram';
    }

    public function send(mixed $notifiable, Notification $notification): void
    {
        if (! $this->client->enabled() || ! $notifiable instanceof User || $notifiable->telegram_chat_id === null || ! $notification instanceof ReachesTelegram) {
            return;
        }

        $message = $notification->telegram();

        if ($message === null) {
            return;
        }

        $setting = StudioSettings::current()->telegramEvent($message->event);

        if (! $setting['on']) {
            return;
        }

        if ($setting['when'] === 'hourly') {
            TelegramPending::create([
                'user_id' => $notifiable->getKey(),
                'event' => $message->event->value,
                'title' => $message->title,
                'line' => $message->line,
                'url' => $message->url,
                'count' => $message->count,
            ]);

            return;
        }

        SendTelegramMessage::dispatch($notifiable->telegram_chat_id, $message->html())->afterCommit();
    }
}
