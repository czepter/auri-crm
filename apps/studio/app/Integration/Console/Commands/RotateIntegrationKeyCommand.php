<?php

namespace App\Integration\Console\Commands;

use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use Illuminate\Console\Command;

class RotateIntegrationKeyCommand extends Command
{
    protected $signature = 'integrations:rotate-key';

    protected $description = 'Re-encrypts every integration secret under the newest INTEGRATIONS_KEK version.';

    public function handle(): int
    {
        $cipher = IntegrationCipher::fromConfig();

        if (! $cipher->configured()) {
            $this->error('INTEGRATIONS_KEK is not set.');

            return self::FAILURE;
        }

        $rows = StudioIntegration::query()->withoutGlobalScope('tenant')
            ->whereNotNull('secret_ciphertext')
            ->where('secret_key_version', '!=', $cipher->currentVersion())
            ->get();

        foreach ($rows as $row) {
            $sealed = $cipher->reseal($row->secret_ciphertext, $row->secret_nonce, $row->secret_key_version, $row->tenant_id, $row->kind);
            $row->forceFill([
                'secret_ciphertext' => $sealed['ciphertext'],
                'secret_nonce' => $sealed['nonce'],
                'secret_key_version' => $sealed['version'],
            ])->save();
        }

        $this->info("Re-encrypted {$rows->count()} integration secret(s) under version {$cipher->currentVersion()}.");

        return self::SUCCESS;
    }
}
