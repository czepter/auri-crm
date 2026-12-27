<?php

namespace App\Integration\Console\Commands;

use App\Integration\Actions\TestIntegration;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use Illuminate\Console\Command;

class CheckIntegrationsCommand extends Command
{
    protected $signature = 'integrations:check';

    protected $description = 'Tests every enabled integration against its provider and records the status.';

    public function handle(TestIntegration $test): int
    {
        if (! IntegrationCipher::fromConfig()->configured()) {
            $this->info('INTEGRATIONS_KEK is not set; nothing to check.');

            return self::SUCCESS;
        }

        $integrations = StudioIntegration::query()->where('enabled', true)->whereNotNull('secret_ciphertext')->get();

        foreach ($integrations as $integration) {
            $test($integration);
        }

        $this->info("Checked {$integrations->count()} integration(s).");

        return self::SUCCESS;
    }
}
