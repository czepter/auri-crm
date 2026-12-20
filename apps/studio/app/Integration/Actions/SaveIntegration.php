<?php

namespace App\Integration\Actions;

use App\Enums\Capability;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use App\Models\User;
use App\Support\AuditLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Checked here rather than at the route, like RotateInboundSecret: no api
 * route or token scope reaches this, and a second caller must not arrive
 * ungated.
 */
class SaveIntegration
{
    /** @param array{secret?: ?string, config?: array<string, mixed>, enabled?: bool} $input */
    public function __invoke(?User $actor, IntegrationKind $kind, #[\SensitiveParameter] array $input): StudioIntegration
    {
        if (! ($actor?->can(Capability::ManageSettings->value) ?? false)) {
            throw new HttpException(403);
        }

        $integration = StudioIntegration::query()->firstOrNew(['kind' => $kind]);
        $changed = [];

        if (filled($input['secret'] ?? null)) {
            $sealed = IntegrationCipher::fromConfig()->encrypt($input['secret'], config('tenancy.tenant_id'), $kind);
            $integration->forceFill([
                'secret_ciphertext' => $sealed['ciphertext'],
                'secret_nonce' => $sealed['nonce'],
                'secret_key_version' => $sealed['version'],
                'secret_last4' => mb_substr($input['secret'], -4),
                'status' => IntegrationStatus::Off,
                'status_checked_at' => null,
                'status_error_code' => null,
                'status_error' => null,
            ]);
            $changed[] = 'secret';
        }

        if (array_key_exists('config', $input)) {
            $integration->config = $input['config'];
            $changed[] = 'config';
        }

        if (array_key_exists('enabled', $input)) {
            $integration->enabled = $input['enabled'];
            $changed[] = 'enabled';
        }

        $integration->updated_by = $actor->id;
        $integration->save();

        AuditLogger::record(event: 'integration.saved', actor: $actor, context: ['kind' => $kind->value, 'changed' => $changed]);

        return $integration;
    }
}
