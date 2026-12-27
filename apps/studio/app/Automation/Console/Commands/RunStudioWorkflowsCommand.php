<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\RunStudioWorkflows;
use Illuminate\Console\Command;

class RunStudioWorkflowsCommand extends Command
{
    protected $signature = 'workflows:run-studio';

    protected $description = 'Creates the internal tasks of the quarterly, yearly and campaign workflows that are due.';

    public function handle(RunStudioWorkflows $run): int
    {
        $this->info("Created {$run()} studio task(s).");

        return self::SUCCESS;
    }
}
