<?php

namespace App\Staff\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Staff\Screens\ReadStartOfDay;
use App\Support\LiveUpdate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(ReadStartOfDay $readStartOfDay): Response
    {
        $viewer = auth('staff')->user();
        $data = $readStartOfDay($viewer);

        return Inertia::render(
            'Uebersicht',
            array_map(LiveUpdate::live(...), $data),
        );
    }
}
