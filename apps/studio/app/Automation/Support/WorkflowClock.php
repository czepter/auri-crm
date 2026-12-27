<?php

namespace App\Automation\Support;

use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Workflow timing on the studio's wall clock; every result is UTC, which is
 * what wake_at stores. Days, weeks and months keep the local time of day
 * across a clock change, hours count elapsed time. A local time that does
 * not exist (spring forward) moves forward by the gap, one that exists twice
 * (fall back) is its second occurrence, in standard time.
 */
class WorkflowClock
{
    /** A negative amount counts back: "7 days before the shoot". */
    public function offset(CarbonInterface $from, int $amount, string $unit, ?string $time = null): CarbonImmutable
    {
        $local = $this->local($from);

        $at = match ($unit) {
            'hours' => $local->utc()->addHours($amount)->setTimezone($local->timezone),
            'days' => $local->addDays($amount),
            'weeks' => $local->addWeeks($amount),
            'months' => $local->addMonthsNoOverflow($amount),
        };

        return ($time === null ? $at : $this->at($at, $time))->utc();
    }

    /** $at itself when it lies inside the studio's send window, otherwise the window's next opening. */
    public function sendable(CarbonInterface $at): CarbonImmutable
    {
        $settings = StudioSettings::current();
        $local = $this->local($at);

        if ($settings->workflow_send_from === null) {
            return $local->utc();
        }

        $opens = $this->at($local, $settings->workflow_send_from);
        $closes = $this->at($local, $settings->workflow_send_until);

        $inside = $opens->lessThan($closes)
            ? $local->greaterThanOrEqualTo($opens) && $local->lessThan($closes)
            : $local->greaterThanOrEqualTo($opens) || $local->lessThan($closes);

        return match (true) {
            $inside => $local->utc(),
            $local->lessThan($opens) => $opens->utc(),
            default => $this->at($local->addDay(), $settings->workflow_send_from)->utc(),
        };
    }

    /** Whether a step due at $due is past the studio's grace and is skipped instead of caught up. */
    public function late(CarbonInterface $due): bool
    {
        return $due->lessThan(now()->subHours(StudioSettings::current()->workflow_grace_hours));
    }

    /** Parsed from the date rather than set on the instant, so a doubled hour does not depend on which side $day was on. */
    private function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("{$day->toDateString()} {$time}", $day->timezone);
    }

    private function local(CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(StudioSettings::current()->localTimezone());
    }
}
