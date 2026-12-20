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

        if ($date === null) {
            return 'unknown';
        }

        $conflicts = collect($this->availability->forDate($date, $case))
            ->filter(fn (DateConflictData $conflict) => in_array($conflict->source, ['shoot', 'closure'], true));

        $booked = $conflicts->contains(fn (DateConflictData $conflict) => $conflict->source === 'closure'
            || ClientCase::query()->where('public_id', $conflict->projectId)->whereNotNull('booked_at')->exists());

        return match (true) {
            $booked => 'booked',
            $conflicts->isNotEmpty() => 'conflict',
            default => 'free',
        };
    }

    /** What a test run shows at a calendar branch (AURIC-199): free, short_notice, conflict, booked or unknown. */
    public function summary(ClientCase $case): string
    {
        $status = $this->status($case);

        return $status === 'free' && $this->shortNotice($case) ? 'short_notice' : $status;
    }

    public function shortNotice(ClientCase $case): ?bool
    {
        $date = $this->date($case);

        if ($date === null) {
            return null;
        }

        $settings = StudioSettings::current();

        return now($settings->localTimezone())->startOfDay()->diffInDays($date, false) < $settings->short_notice_days;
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
