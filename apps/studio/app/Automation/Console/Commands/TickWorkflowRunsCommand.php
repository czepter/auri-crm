<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\TickWorkflowRuns;
use Illuminate\Console\Command;

class TickWorkflowRunsCommand extends Command
{
    protected $signature = 'workflows:tick';

    protected $description = 'Wakes waiting workflow runs whose time has come.';

    public function handle(TickWorkflowRuns $tick): int
    {
        $metrics = $tick();

        $this->info("Woke {$metrics['woken']} workflow run(s), max delay {$metrics['max_delay_seconds']} s, {$metrics['open']} open, {$metrics['failed']} failed.");

        return self::SUCCESS;
    }
}
