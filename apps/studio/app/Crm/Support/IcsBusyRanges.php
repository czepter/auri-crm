<?php

namespace App\Crm\Support;

use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeZone;

// ponytail: RRULE covers FREQ, INTERVAL, COUNT, UNTIL, WKST and weekly BYDAY; anything else blocks the first date only.
class IcsBusyRanges
{
    private const MONTHS_AHEAD = 18;

    // Counted from DTSTART: a daily series older than 27 years no longer reaches today.
    private const MAX_OCCURRENCES = 10000;

    private const WEEKDAYS = ['SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6];

    /** @return list<array{starts_on: string, ends_on: string}> */
    public static function parse(string $ics, string $timezone): array
    {
        $events = [];
        $event = null;

        foreach (preg_split('/\r\n|\r|\n/', preg_replace('/\r?\n[ \t]/', '', $ics)) as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $event = [];
            } elseif ($line === 'END:VEVENT' && $event !== null) {
                $events[] = $event;
                $event = null;
            } elseif ($event !== null && preg_match('/^([A-Z-]+)((?:;(?:"[^"]*"|[^":;])*)*):(.*)$/i', $line, $property)) {
                $name = strtoupper($property[1]);
                $value = [$property[2], trim($property[3])];

                if ($name === 'EXDATE') {
                    $event[$name][] = $value;
                } else {
                    $event[$name] ??= $value;
                }
            }
        }

        // An edited instance is its own VEVENT and replaces the one its series would put there.
        $replaced = [];

        foreach ($events as $event) {
            if ($instance = self::moment($event['RECURRENCE-ID'] ?? null, $timezone)) {
                $replaced[$event['UID'][1] ?? ''][$instance->getTimestamp()] = true;
            }
        }

        $ranges = [];

        foreach ($events as $event) {
            $skip = isset($event['RRULE']) ? ($replaced[$event['UID'][1] ?? ''] ?? []) : [];

            foreach (self::ranges($event, $timezone, $skip) as $range) {
                $ranges[implode('/', $range)] = $range;
            }
        }

        return array_values($ranges);
    }

    /** @param array<int, true> $skip */
    private static function ranges(array $event, string $timezone, array $skip): array
    {
        $start = self::moment($event['DTSTART'] ?? null, $timezone);

        if ($start === null
            || strtoupper($event['STATUS'][1] ?? '') === 'CANCELLED'
            || strtoupper($event['TRANSP'][1] ?? '') === 'TRANSPARENT') {
            return [];
        }

        $end = self::moment($event['DTEND'] ?? null, $timezone) ?? match (true) {
            isset($event['DURATION']) => $start->add(new DateInterval($event['DURATION'][1])),
            strlen($event['DTSTART'][1]) === 8 => $start->addDay(),
            default => $start,
        };
        $length = $start->diff($end->setTimezone($start->timezone));

        foreach ($event['EXDATE'] ?? [] as [$parameters, $values]) {
            foreach (explode(',', $values) as $value) {
                if ($excluded = self::moment([$parameters, $value], $timezone)) {
                    $skip[$excluded->getTimestamp()] = true;
                }
            }
        }

        $ranges = [];

        foreach (self::occurrences($event, $start, $timezone) as $occurrence) {
            if (isset($skip[$occurrence->getTimestamp()])) {
                continue;
            }

            $from = $occurrence->setTimezone($timezone);
            $to = $occurrence->add($length)->setTimezone($timezone);
            // DTEND is exclusive.
            $last = $to->greaterThan($from) ? $to->subSecond() : $from;

            $ranges[] = ['starts_on' => $from->toDateString(), 'ends_on' => $last->toDateString()];
        }

        return $ranges;
    }

    /**
     * Stepped in the event's own zone, so a series keeps its wall time across DST.
     *
     * @return iterable<CarbonImmutable>
     */
    private static function occurrences(array $event, CarbonImmutable $start, string $timezone): iterable
    {
        yield $start;

        preg_match_all('/([A-Z]+)=([^;]*)/', strtoupper($event['RRULE'][1] ?? ''), $parts);
        $rule = array_combine($parts[1], $parts[2]);
        $frequency = $rule['FREQ'] ?? '';
        $interval = $rule['INTERVAL'] ?? '1';
        $count = $rule['COUNT'] ?? (string) self::MAX_OCCURRENCES;
        $until = isset($rule['UNTIL']) ? self::moment(['', $rule['UNTIL']], $start->timezoneName) : null;
        $weekStart = self::WEEKDAYS[$rule['WKST'] ?? 'MO'] ?? null;
        $days = isset($rule['BYDAY']) ? explode(',', $rule['BYDAY']) : [];

        if (array_diff_key($rule, array_flip(['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'WKST', 'BYDAY']))
            || ! in_array($frequency, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)
            || ! preg_match('/^[1-9]\d{0,2}$/', $interval)
            || ! ctype_digit($count)
            || (isset($rule['UNTIL']) && $until === null)
            || $weekStart === null
            || ($days !== [] && $frequency !== 'WEEKLY')
            || array_diff($days, array_keys(self::WEEKDAYS))) {
            return;
        }

        $weekdays = $days === [] ? [$start->dayOfWeek] : array_map(fn (string $day) => self::WEEKDAYS[$day], $days);
        $offsets = array_map(fn (int $day) => ($day - $weekStart + 7) % 7, $weekdays);
        sort($offsets);
        $week = $start->subDays(($start->dayOfWeek - $weekStart + 7) % 7);

        $last = CarbonImmutable::now($timezone)->addMonthsNoOverflow(self::MONTHS_AHEAD)->endOfDay();

        if ($until !== null) {
            $last = $last->min(strlen($rule['UNTIL']) === 8 ? $until->endOfDay() : $until);
        }

        $left = min((int) $count, self::MAX_OCCURRENCES) - 1;

        for ($period = 0; $period < self::MAX_OCCURRENCES && $left > 0; $period++) {
            $step = $period * (int) $interval;
            $candidates = match ($frequency) {
                'DAILY' => [$start->addDays($step)],
                'WEEKLY' => array_map(fn (int $offset) => $week->addDays(7 * $step + $offset), $offsets),
                'MONTHLY' => [$start->addMonthsNoOverflow($step)],
                'YEARLY' => [$start->addMonthsNoOverflow(12 * $step)],
            };

            foreach ($candidates as $candidate) {
                if ($candidate->greaterThan($last)) {
                    return;
                }

                // A month without the start's day has no occurrence.
                if ($candidate->lessThanOrEqualTo($start)
                    || (in_array($frequency, ['MONTHLY', 'YEARLY'], true) && $candidate->day !== $start->day)) {
                    continue;
                }

                yield $candidate;

                if (--$left === 0) {
                    return;
                }
            }
        }
    }

    private static function moment(?array $property, string $timezone): ?CarbonImmutable
    {
        [$parameters, $value] = $property ?? ['', ''];

        if (! preg_match('/^\d{8}(T\d{6}Z?)?$/', $value)) {
            return null;
        }

        preg_match('/TZID="?([^";]+)/i', $parameters, $tzid);

        $zone = match (true) {
            str_ends_with($value, 'Z') => 'UTC',
            in_array($tzid[1] ?? '', DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) => $tzid[1],
            default => $timezone,
        };

        return CarbonImmutable::parse(rtrim($value, 'Z'), $zone);
    }
}
