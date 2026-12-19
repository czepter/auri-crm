<?php

namespace App\Integration\Actions;

use App\Integration\Enums\IntegrationKind;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use App\Integration\Support\ResolvedIntegration;

/** The only place an integration secret is decrypted. */
class ResolveIntegration
{
    public function __invoke(string $studioId, IntegrationKind $kind): ?ResolvedIntegration
    {
        $cipher = IntegrationCipher::fromConfig();

        if (! $cipher->configured()) {
            return null;
        }

        $integration = StudioIntegration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $studioId)
            ->where('kind', $kind)
            ->first();

        if (! $integration?->hasSecret()) {
            return null;
        }

        return new ResolvedIntegration(
            kind: $kind,
            enabled: $integration->enabled,
            config: $integration->config ?? [],
            secret: $cipher->decrypt($integration->secret_ciphertext, $integration->secret_nonce, $integration->secret_key_version, $studioId, $kind),
        );
    }
}
