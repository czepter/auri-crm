<?php

namespace App\Automation\Support;

use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Data\DateConflictData;
use App\Crm\Models\ClientCase;
use App\Models\StudioSettings;

/**
 * AURIC-148: the requested date against booked shoots and closures. A shoot
 * of a case not yet booked (only requested, or quote accepted without the
 * booking, AURIC-33) is a possible conflict, never a taken day. Absences and
 * private calendars do not decide whether the studio can take the date.
 */
class WishDateCalendar
{
    public function __construct(private readonly CheckDateAvailability $availability) {}

    /** @return 'unknown'|'booked'|'conflict'|'free' */
    public function status(ClientCase $case): string
    {
        $date = $this->date($case);

        return $date === null ? 'unknown' : $this->found($date, $case)[0];
    }

    /**
     * AURIC-199: the exit of the calendar block and its log line, null
     * without a date. A possible conflict leaves as booked, with its reason.
     *
     * @return array{0: 'free'|'booked'|'short_notice', 1: string}|null
     */
    public function check(ClientCase $case, ?int $shortNoticeDays = null): ?array
    {
        $date = $this->date($case);

        if ($date === null) {
            return null;
        }

        [$status, $reason] = $this->found($date, $case);

        if ($status !== 'free') {
            return ['booked', "Wunschtermin: belegt ({$reason})"];
        }

        $days = $this->daysUntil($date);

        return $days < ($shortNoticeDays ?? StudioSettings::current()->short_notice_days)
            ? ['short_notice', 'Wunschtermin: kurzfristig ('.($days === 1 ? 'in 1 Tag' : "in {$days} Tagen").')']
            : ['free', 'Wunschtermin: frei'];
    }

    public function shortNotice(ClientCase $case): ?bool
    {
        $date = $this->date($case);

        if ($date === null) {
            return null;
        }

        return $this->daysUntil($date) < StudioSettings::current()->short_notice_days;
    }

    /** @return array{0: 'booked'|'conflict'|'free', 1: ?string} */
    private function found(string $date, ClientCase $case): array
    {
        $conflicts = collect($this->availability->forDate($date, $case))
            ->filter(fn (DateConflictData $conflict) => in_array($conflict->source, ['shoot', 'closure'], true));

        return match (true) {
            $conflicts->contains(fn (DateConflictData $conflict) => $conflict->source === 'closure') => ['booked', 'Schließtag'],
            $conflicts->contains(fn (DateConflictData $conflict) => ClientCase::query()->where('public_id', $conflict->projectId)->whereNotNull('booked_at')->exists()) => ['booked', 'gebuchtes Shooting'],
            $conflicts->isNotEmpty() => ['conflict', 'möglicher Konflikt'],
            default => ['free', null],
        };
    }

    private function daysUntil(string $date): int
    {
        return (int) now(StudioSettings::current()->localTimezone())->startOfDay()->diffInDays($date, false);
    }

    /** A missing, cancelled or past date is unclear: no text block is chosen for it. */
    private function date(ClientCase $case): ?string
    {
        $shoot = $case->primaryShoot;
        $today = now(StudioSettings::current()->localTimezone())->toDateString();

        if ($shoot === null || $shoot->isCancelled() || $shoot->date === null || $shoot->date->toDateString() < $today) {
            return null;
        }

        return $shoot->date->toDateString();
    }
}
