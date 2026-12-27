<?php

namespace App\Notifications\Support;

use Illuminate\Support\Facades\Http;

class TelegramClient
{
    public function enabled(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.bot_username'));
    }

    public function send(int|string $chatId, string $html): void
    {
        $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ]);
    }

    public function setWebhook(string $url, string $secret): void
    {
        $this->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message']]);
    }

    /** @param array<string, mixed> $payload */
    private function call(string $method, array $payload): void
    {
        Http::timeout(10)
            ->post('https://api.telegram.org/bot'.config('services.telegram.bot_token').'/'.$method, $payload)
            ->throw();
    }
}
