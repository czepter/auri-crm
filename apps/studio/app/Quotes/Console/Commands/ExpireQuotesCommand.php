<?php

namespace App\Quotes\Console\Commands;

use App\Quotes\Actions\ExpireQuotes;
use Illuminate\Console\Command;

class ExpireQuotesCommand extends Command
{
    protected $signature = 'quotes:expire';

    protected $description = 'Sets sent quotes past their valid_until date to expired.';

    public function handle(ExpireQuotes $expire): int
    {
        $this->info("Expired {$expire()} quote(s).");

        return self::SUCCESS;
    }
}
