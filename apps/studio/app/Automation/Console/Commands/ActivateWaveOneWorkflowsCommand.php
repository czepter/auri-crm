<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\ActivateWaveOneWorkflows;
use App\Models\StudioSettings;
use Illuminate\Console\Command;

class ActivateWaveOneWorkflowsCommand extends Command
{
    protected $signature = 'workflows:activate-wave-1';

    protected $description = 'Switches Anfrage, Nach dem Shooting and Zahlungen to draft mode, for a studio listed in WORKFLOW_WAVE_1_STUDIOS.';

    public function handle(ActivateWaveOneWorkflows $activate): int
    {
        $studio = config('tenancy.tenant_id');

        if (! in_array($studio, config('automation.wave_1_studios'), true)) {
            $this->error("Studio {$studio} is not listed in WORKFLOW_WAVE_1_STUDIOS; nothing changed.");

            return self::FAILURE;
        }

        if (StudioSettings::current()->onboarding_completed_at === null) {
            $this->error("Studio {$studio} has not completed onboarding; nothing changed.");

            return self::FAILURE;
        }

        foreach ($activate() as $key => $change) {
            $this->line(sprintf(
                '%s: %s, %s',
                $key,
                $change['updated'] ? 'updated to the current standard' : 'graph unchanged',
                $change['activated'] ? 'switched to draft' : 'already draft',
            ));
        }

        return self::SUCCESS;
    }
}
