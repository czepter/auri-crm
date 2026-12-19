<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\RecoverWorkflowRuns;
use Illuminate\Console\Command;

class RecoverWorkflowRunsCommand extends Command
{
    protected $signature = 'workflows:recover-runs';

    protected $description = 'Advances running workflow runs whose lease has expired.';

    public function handle(RecoverWorkflowRuns $recover): int
    {
        $this->info("Recovered {$recover()} workflow run(s).");

        return self::SUCCESS;
    }
}
