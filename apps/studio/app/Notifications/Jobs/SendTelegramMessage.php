<?php

namespace App\Notifications\Jobs;

use App\Notifications\Support\TelegramClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SendTelegramMessage implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(
        private readonly int $chatId,
        private readonly string $html,
    ) {
        $this->onQueue('mail');
    }

    public function handle(TelegramClient $client): void
    {
        $client->send($this->chatId, $this->html);
    }
}
