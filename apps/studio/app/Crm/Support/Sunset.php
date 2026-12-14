<?php

namespace App\Crm\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

class Sunset
{
    /** Null on a polar day or night. */
    public static function at(DateTimeInterface $date, float $latitude, float $longitude): ?CarbonImmutable
    {
        $noon = CarbonImmutable::parse($date->format('Y-m-d').' 12:00', ShootCalendar::VENUE_TIMEZONE);
        $sunset = date_sun_info($noon->getTimestamp(), $latitude, $longitude)['sunset'];

        return is_int($sunset)
            ? CarbonImmutable::createFromTimestamp($sunset, ShootCalendar::VENUE_TIMEZONE)->roundMinute()
            : null;
    }
}
