<?php

namespace App\Portal\Screens;

use App\Crm\Data\TimelineEntryData;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Shoot;
use App\Crm\Models\TimelineEntry;
use App\Crm\Support\Sunset;

class ReadShootDay
{
    public function __invoke(Shoot $shoot, bool $forCrew = false): array
    {
        abort_if($shoot->date === null || $shoot->isCancelled(), 404);

        $shoot->loadMissing(['case', 'timeline', 'crew.user']);

        return [
            'case' => $shoot->case->name,
            'title' => $shoot->label ?? $shoot->kind,
            'date' => $shoot->date->format('Y-m-d'),
            'callTime' => $shoot->call_time === null ? null : substr((string) $shoot->call_time, 0, 5),
            'endTime' => $shoot->end_time === null ? null : substr((string) $shoot->end_time, 0, 5),
            'venue' => $shoot->venue(),
            'sunset' => $shoot->latitude === null || $shoot->longitude === null
                ? null
                : Sunset::at($shoot->date, $shoot->latitude, $shoot->longitude)?->format('H:i'),
            'timeline' => $shoot->timeline->map(fn (TimelineEntry $entry) => $forCrew
                ? TimelineEntryData::fromEntry($entry)
                : TimelineEntryData::fromEntry($entry)->except('note'))->all(),
            'crew' => $shoot->crew->map(fn (CrewAssignment $assignment) => [
                'name' => $assignment->user->name,
                'phone' => $assignment->user->phone,
            ])->all(),
        ];
    }
}
