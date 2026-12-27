<?php

namespace App\Notifications\Console\Commands;

use App\Notifications\Data\TelegramMessage;
use App\Notifications\Enums\TelegramEvent;
use App\Notifications\Models\TelegramPending;
use App\Notifications\Support\TelegramClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;

class SendTelegramBundlesCommand extends Command
{
    protected $signature = 'telegram:send-bundles';

    protected $description = 'Sends one Telegram message per person for everything bundled since the last run.';

    private const LINES_PER_EVENT = 5;

    public function handle(TelegramClient $client): int
    {
        if (! $client->enabled()) {
            return self::SUCCESS;
        }

        TelegramPending::query()
            ->with('user')
            ->whereHas('user', fn ($users) => $users->whereNotNull('telegram_chat_id'))
            ->orderBy('id')
            ->get()
            ->groupBy('user_id')
            ->each(function (Collection $rows) use ($client) {
                try {
                    $client->send($rows->first()->user->telegram_chat_id, $this->compose($rows));
                } catch (RequestException $exception) {
                    report($exception);

                    return;
                }

                TelegramPending::query()->whereKey($rows->modelKeys())->delete();
            });

        return self::SUCCESS;
    }

    /** @param Collection<int, TelegramPending> $rows */
    private function compose(Collection $rows): string
    {
        $parts = $rows->groupBy('event')->map(function (Collection $group) {
            if ($group->count() === 1) {
                $row = $group->first();

                return implode("\n", array_filter(['<b>'.e($row->title).'</b>', $row->line === null ? null : e($row->line)]));
            }

            $title = TelegramEvent::from($group->first()->event)->bundled($group->sum('count'));
            $lines = $group->pluck('line')->filter()->unique()->take(self::LINES_PER_EVENT)->map(fn (string $line) => e($line));

            return implode("\n", ['<b>'.e($title).'</b>', ...$lines]);
        });

        $urls = $rows->pluck('url')->unique();

        return $parts->implode("\n\n")."\n\n".TelegramMessage::link($urls->count() === 1 ? $urls->first() : url('/'));
    }
}
