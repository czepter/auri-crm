<?php

namespace Tests\Support;

use App\Crm\Models\ClientCase;
use App\Payments\Support\ServiceDate;
use Carbon\CarbonImmutable;

/**
 * Feature tests about something else bill projects without shoot or handover;
 * for them the studio "named" today. tests/Feature/Tax/ServiceDateTest.php
 * runs against the real one.
 */
class AssumedServiceDate extends ServiceDate
{
    public function for(?ClientCase $project, ?string $given): CarbonImmutable
    {
        return parent::for($project, $given) ?? CarbonImmutable::today();
    }
}
