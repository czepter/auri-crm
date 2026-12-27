<?php

namespace App\Notifications\Console\Commands;

use App\Notifications\Support\TelegramClient;
use Illuminate\Console\Command;

class SetTelegramWebhookCommand extends Command
{
    protected $signature = 'telegram:set-webhook';

    protected $description = 'Registers this installation\'s /telegram/webhook with the bot.';

    public function handle(TelegramClient $client): int
    {
        $secret = config('services.telegram.webhook_secret');

        if (! $client->enabled() || blank($secret)) {
            $this->error('TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME und TELEGRAM_WEBHOOK_SECRET müssen gesetzt sein.');

            return self::FAILURE;
        }

        $url = rtrim(config('app.url'), '/').'/telegram/webhook';
        $client->setWebhook($url, $secret);
        $this->info($url);

        return self::SUCCESS;
    }
}
