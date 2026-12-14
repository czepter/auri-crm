<?php

namespace App\Crm\Actions;

use App\Crm\Models\ExternalBusyRange;
use App\Crm\Support\IcsBusyRanges;
use App\Models\StudioSettings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class SyncExternalCalendar
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public function connect(User $user, ?string $url): void
    {
        $ranges = $url === null ? [] : $this->read($url);

        DB::transaction(function () use ($user, $url, $ranges) {
            $user->forceFill(['external_calendar_url' => $url])->save();
            $this->replace($user, $ranges);
        });
    }

    public function refresh(User $user): void
    {
        $url = $user->external_calendar_url;
        $ranges = $this->read($url);

        DB::transaction(function () use ($user, $url, $ranges) {
            // The address may have changed or gone while the fetch was running.
            if (User::query()->lockForUpdate()->find($user->id)?->external_calendar_url === $url) {
                $this->replace($user, $ranges);
            }
        });
    }

    private function replace(User $user, array $ranges): void
    {
        ExternalBusyRange::query()->where('user_id', $user->id)->delete();

        foreach ($ranges as $range) {
            ExternalBusyRange::create([...$range, 'user_id' => $user->id]);
        }
    }

    /** @return list<array{starts_on: string, ends_on: string}> */
    private function read(string $url): array
    {
        try {
            $ics = $this->fetch($url);
            $timezone = StudioSettings::current()->localTimezone();
            $today = now($timezone)->toDateString();

            return array_values(array_filter(
                IcsBusyRanges::parse($ics, $timezone),
                fn (array $range) => $range['ends_on'] >= $today,
            ));
        } catch (Throwable $e) {
            // The address is a credential and client exceptions quote it, so
            // neither the message nor the chain may reach a log.
            throw new RuntimeException('External calendar unreadable: '.$e::class);
        }
    }

    private function fetch(string $url): string
    {
        ['scheme' => $scheme, 'host' => $host] = $parts = parse_url($url);
        $port = $parts['port'] ?? (strtolower($scheme) === 'https' ? 443 : 80);
        $addresses = gethostbynamel($host) ?: [];

        if (! in_array(strtolower($scheme), ['http', 'https'], true) || $addresses === []) {
            throw new RuntimeException('Refused address');
        }

        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                throw new RuntimeException('Refused address');
            }
        }

        $body = Http::withOptions([
            // A redirect or a second DNS answer would slip past the check above.
            'allow_redirects' => false,
            'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$addresses[0]}"]],
            // Uncompressed, so the cap counts what lands in memory.
            'decode_content' => false,
            'progress' => function ($total, $downloaded) {
                if ($downloaded > self::MAX_BYTES) {
                    throw new RuntimeException('Too large');
                }
            },
        ])->connectTimeout(5)->timeout(10)->get($url)->throw()->body();

        if (strlen($body) > self::MAX_BYTES || ! str_contains($body, 'BEGIN:VCALENDAR')) {
            throw new RuntimeException('Not a calendar');
        }

        return $body;
    }
}
