<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Models\CrewAssignment;
use App\Http\Controllers\Controller;
use App\Portal\Screens\ReadShootDay;
use Inertia\Inertia;
use Inertia\Response;

/** One shoot's day, read by the client signed in and by crew through a signed link. */
class ShootDayController extends Controller
{
    public function client(string $case, string $shoot, ReadShootDay $read): Response
    {
        $found = auth('portal')->user()->visibleProjects()
            ->where('cases.public_id', $case)
            ->firstOrFail();

        abort_if($found->clientMayEditDetails(), 404);

        return Inertia::render('ShootDay', [
            'day' => $read($found->shoots()->where('public_id', $shoot)->firstOrFail()),
            'back' => "/projekte/{$found->public_id}",
        ]);
    }

    public function crew(CrewAssignment $assignment, ReadShootDay $read): Response
    {
        return Inertia::render('ShootDay', ['day' => $read($assignment->shoot, forCrew: true), 'back' => null]);
    }
}
