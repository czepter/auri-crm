<?php

namespace App\Crm\Console\Commands;

use App\Crm\Actions\SyncExternalCalendar;
use App\Models\User;
use Illuminate\Console\Command;

class SyncExternalCalendarsCommand extends Command
{
    protected $signature = 'calendar:sync-external';

    protected $description = 'Reads the busy dates from every staff member\'s external calendar.';

    public function handle(SyncExternalCalendar $calendar): int
    {
        // rescue(): one unreachable calendar keeps its old dates and stops nobody else's.
        User::query()->whereNotNull('external_calendar_url')->each(
            // Unreported: the error tracker's HTTP breadcrumbs would carry the secret calendar path.
            fn (User $user) => rescue(fn () => $calendar->refresh($user), report: false),
        );

        return self::SUCCESS;
    }
}
