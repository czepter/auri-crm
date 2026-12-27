<?php

namespace App\Privacy\Console\Commands;

use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Privacy\Actions\ApplyRetention;
use Illuminate\Console\Command;

/** #501: der tägliche Lauf der Löschfrist; was er tut, bestimmt `retention_policy`. */
class EraseExpiredInquiries extends Command
{
    protected $signature = 'retention:erase';

    protected $description = 'Anonymisiert oder löscht abgelaufene verlorene und abgelehnte Anfragen, wenn das Studio eine Frist gesetzt hat.';

    public function handle(ApplyRetention $apply): int
    {
        $count = $apply(StudioSettings::current()->retention_months);
        $failed = Contact::query()->whereNotNull('retention_failed_at')->count();

        $this->info("{$count} bearbeitet.");

        if ($failed > 0) {
            $this->warn("{$failed} nicht gelöscht.");
        }

        return self::SUCCESS;
    }
}
