<?php

namespace App\Crm\Support;

use App\Crm\Models\CrewAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/** A crew member's way onto the portal's day page: staff have no portal sign-in. */
class CrewDayLink
{
    public const PATH = '/tagesplan/{assignment}';

    public const ROUTE = 'portal.crew-day';

    public static function for(CrewAssignment $assignment): ?string
    {
        $shoot = $assignment->shoot;

        if ($shoot->date === null || $shoot->isCancelled()) {
            return null;
        }

        // Through the following day, for a shoot that runs past midnight.
        $expires = CarbonImmutable::parse($shoot->date->format('Y-m-d'), ShootCalendar::VENUE_TIMEZONE)->addDay()->endOfDay();

        if ($expires->isPast()) {
            return null;
        }

        // Minted on the admin surface, which registers no portal route to name.
        $routes = new RouteCollection;
        $routes->add((new Route('GET', self::PATH, []))->name(self::ROUTE));
        $url = clone app('url');
        $url->setRoutes($routes);

        return rtrim((string) config('portal.url'), '/')
            .$url->temporarySignedRoute(self::ROUTE, $expires, ['assignment' => $assignment->public_id], false);
    }
}
