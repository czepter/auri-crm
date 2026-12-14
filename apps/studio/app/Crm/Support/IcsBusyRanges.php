<?php

namespace App\Crm\Support;

use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeZone;

// ponytail: RRULE is not expanded, a recurring event blocks its first date only.
class IcsBusyRanges
{
    /** @return list<array{starts_on: string, ends_on: string}> */
    public static function parse(string $ics, string $timezone): array
    {
        $ranges = [];
        $event = null;

        foreach (preg_split('/\r\n|\r|\n/', preg_replace('/\r?\n[ \t]/', '', $ics)) as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $event = [];
            } elseif ($line === 'END:VEVENT' && $event !== null) {
                if ($range = self::range($event, $timezone)) {
                    $ranges[implode('/', $range)] = $range;
                }
                $event = null;
            } elseif ($event !== null && preg_match('/^([A-Z-]+)((?:;(?:"[^"]*"|[^":;])*)*):(.*)$/i', $line, $property)) {
                $event[strtoupper($property[1])] ??= [$property[2], trim($property[3])];
            }
        }

        return array_values($ranges);
    }

    private static function range(array $event, string $timezone): ?array
    {
        $start = self::moment($event['DTSTART'] ?? null, $timezone);

        if ($start === null
            || strtoupper($event['STATUS'][1] ?? '') === 'CANCELLED'
            || strtoupper($event['TRANSP'][1] ?? '') === 'TRANSPARENT') {
            return null;
        }

        $end = self::moment($event['DTEND'] ?? null, $timezone) ?? match (true) {
            isset($event['DURATION']) => $start->add(new DateInterval($event['DURATION'][1])),
            strlen($event['DTSTART'][1]) === 8 => $start->addDay(),
            default => $start,
        };

        // DTEND is exclusive.
        $last = $end->greaterThan($start) ? $end->subSecond() : $start;

        return ['starts_on' => $start->toDateString(), 'ends_on' => $last->toDateString()];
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

        return CarbonImmutable::parse(rtrim($value, 'Z'), $zone)->setTimezone($timezone);
    }
}
