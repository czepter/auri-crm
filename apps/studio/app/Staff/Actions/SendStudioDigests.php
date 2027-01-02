<?php

namespace App\Staff\Actions;

use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
use App\Models\User;
use App\Notifications\Enums\NotificationMode;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Staff\Notifications\StudioDigest;
use App\Staff\Support\StudioEvents;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * T-11's summary, run daily. Whether a person is due is read from their own
 * last send rather than from the calendar — a weekly digest is "seven days
 * since the last one", so a missed run catches up on the next one instead of
 * skipping a week.
 *
 * Only events set to "Zusammenfassung" travel in it: an event still on
 * `sofort` was mailed when it happened, and carrying it again here would
 * announce it twice. T-23 turned that choice into a stored mode, so this
 * reads `digest` rather than inferring it from a silenced mail channel —
 * the morning briefing silences the same channel and means something else.
 */
class SendStudioDigests
{
    private const PERIODS = ['daily' => 1, 'weekly' => 7, 'monthly' => 30];

    private const CHUNK_SIZE = 500;

    private const MAX_LINES_PER_TYPE = 20;

    private const MAX_FAVORITE_GALLERIES = 20;

    private const MAX_BODY_CHARS = 160;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly NotificationPreferences $preferences,
    ) {}

    /** @return int mails sent */
    public function __invoke(): int
    {
        $sent = 0;

        foreach (User::query()->whereNotNull('digest_frequency')->get() as $user) {
            try {
                if ($this->sendForUser($user)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    private function sendForUser(User $user): bool
    {
        $days = self::PERIODS[$user->digest_frequency] ?? null;

        if ($days === null) {
            return false;
        }

        $until = CarbonImmutable::now()->startOfSecond();
        $since = $user->digest_sent_at ?? $until->subDays($days);

        if ($user->digest_sent_at !== null && $user->digest_sent_at->addDays($days)->isFuture()) {
            return false;
        }

        $previousSentAt = $user->digest_sent_at?->toDateTimeString();
        $digested = $this->digested($user);

        if ($digested === []) {
            $user->forceFill(['digest_sent_at' => $until])->save();

            return false;
        }

        $totalCount = 0;
        /** @var array<string, array{title: string, count: int, lines: list<string>}> $priority */
        $priority = [];
        $commentCount = 0;
        /** @var list<string> $commentLines */
        $commentLines = [];
        /** @var array<string, array{label: string, count: int}> $favorites */
        $favorites = [];

        DB::table('in_app_notifications')
            ->select(['id', 'type', 'data'])
            ->where('tenant_id', $user->tenant_id)
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->where('created_at', '>=', $since)
            ->where('created_at', '<=', $until)
            ->whereIn('type', $digested)
            ->chunkById(self::CHUNK_SIZE, function ($chunk) use (&$totalCount, &$priority, &$commentCount, &$commentLines, &$favorites) {
                foreach ($chunk as $row) {
                    $totalCount++;
                    $data = is_string($row->data) ? (json_decode($row->data, true) ?: []) : [];

                    if ($row->type === AssetFavorited::class) {
                        $key = (string) ($data['gallery_public_id'] ?? $data['gallery_title'] ?? 'gallery');
                        $label = (string) ($data['gallery_title'] ?? $data['body'] ?? 'Galerie');
                        $favorites[$key] = [
                            'label' => $label,
                            'count' => ($favorites[$key]['count'] ?? 0) + 1,
                        ];

                        continue;
                    }

                    if ($row->type === AssetCommented::class) {
                        $commentCount++;
                        if (count($commentLines) < self::MAX_LINES_PER_TYPE) {
                            $commentLines[] = $this->formatLine($row->type, $data);
                        }

                        continue;
                    }

                    $title = $this->titleFor($row->type, $data);
                    $priority[$row->type] ??= ['title' => $title, 'count' => 0, 'lines' => []];
                    $priority[$row->type]['count']++;

                    if (count($priority[$row->type]['lines']) < self::MAX_LINES_PER_TYPE) {
                        $priority[$row->type]['lines'][] = $this->formatLine($row->type, $data);
                    }
                }
            });

        if ($totalCount === 0) {
            $user->forceFill(['digest_sent_at' => $until])->save();

            return false;
        }

        $lines = $this->assembleLines($priority, $commentCount, $commentLines, $favorites);

        $this->notifications->send(
            $user,
            new StudioDigest($totalCount, $lines, $user->getKey(), $previousSentAt, $until->toDateTimeString()),
        );

        // Stamped after dispatch; if the queued mail job later fails for good,
        // StudioDigest::deliveryFailed() atomically rolls digest_sent_at back.
        $user->forceFill(['digest_sent_at' => $until])->save();

        return true;
    }

    /**
     * @param  array<string, array{title: string, count: int, lines: list<string>}>  $priority
     * @param  list<string>  $commentLines
     * @param  array<string, array{label: string, count: int}>  $favorites
     * @return list<string>
     */
    private function assembleLines(array $priority, int $commentCount, array $commentLines, array $favorites): array
    {
        $lines = [];

        foreach ($priority as $group) {
            foreach ($group['lines'] as $line) {
                $lines[] = $line;
            }
            $overflow = $group['count'] - count($group['lines']);
            if ($overflow > 0) {
                $lines[] = "{$group['title']}: {$overflow} weitere";
            }
        }

        foreach ($commentLines as $line) {
            $lines[] = $line;
        }
        $commentOverflow = $commentCount - count($commentLines);
        if ($commentOverflow > 0) {
            $lines[] = "Neuer Kommentar: {$commentOverflow} weitere";
        }

        $galleryGroups = array_values($favorites);
        $shownGalleries = array_slice($galleryGroups, 0, self::MAX_FAVORITE_GALLERIES);
        foreach ($shownGalleries as $group) {
            $prefix = $group['count'] === 1 ? 'Neuer Favorit' : "{$group['count']} neue Favoriten";
            $lines[] = "{$prefix}: {$group['label']}";
        }
        $extraGalleries = array_slice($galleryGroups, self::MAX_FAVORITE_GALLERIES);
        if ($extraGalleries !== []) {
            $extraCount = array_sum(array_column($extraGalleries, 'count'));
            $extraGalleryCount = count($extraGalleries);
            $lines[] = "Weitere Favoriten: {$extraCount} in {$extraGalleryCount} Galerien";
        }

        return $lines;
    }

    /** @param  array<string, mixed>  $data */
    private function titleFor(string $type, array $data): string
    {
        if (isset($data['title']) && is_string($data['title']) && $data['title'] !== '') {
            return $data['title'];
        }

        return match ($type) {
            AssetFavorited::class => 'Neuer Favorit',
            AssetCommented::class => 'Neuer Kommentar',
            default => class_basename($type),
        };
    }

    /** @param  array<string, mixed>  $data */
    private function formatLine(string $type, array $data): string
    {
        $title = $this->titleFor($type, $data);
        $rawBody = (string) ($data['body'] ?? $data['gallery_title'] ?? '');
        $body = Str::limit(trim((string) preg_replace('/\R+/u', ' ', $rawBody)), self::MAX_BODY_CHARS);

        return $body !== '' && $body !== $title ? "{$title}: {$body}" : $title;
    }

    /**
     * The event classes this person reads in the summary rather than at the
     * moment they happen. T-23 made this a stored mode: "mail off" now also
     * describes the morning briefing, and the two collect different rows.
     *
     * @return list<string>
     */
    private function digested(User $user): array
    {
        return collect(StudioEvents::ALL)
            ->filter(fn (string $class) => $this->preferences->mode($user, $class) === NotificationMode::Digest)
            ->values()
            ->all();
    }
}
