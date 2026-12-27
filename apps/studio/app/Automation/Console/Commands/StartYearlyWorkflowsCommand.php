<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\StartYearlyWorkflows;
use Illuminate\Console\Command;

class StartYearlyWorkflowsCommand extends Command
{
    protected $signature = 'workflows:start-yearly';

    protected $description = 'Starts the yearly workflow runs for the next occurrence of every stored date.';

    public function handle(StartYearlyWorkflows $start): int
    {
        $this->info("Started {$start()} yearly workflow run(s).");

        return self::SUCCESS;
    }
}
