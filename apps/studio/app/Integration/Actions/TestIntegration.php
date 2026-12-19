<?php

namespace App\Integration\Actions;

use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationProbe;
use App\Models\User;
use App\Support\AuditLogger;

class TestIntegration
{
    public function __construct(private ResolveIntegration $resolve, private IntegrationProbe $probe) {}

    public function __invoke(StudioIntegration $integration, ?User $actor = null): StudioIntegration
    {
        $resolved = ($this->resolve)($integration->tenant_id, $integration->kind);

        [$code, $message] = $resolved === null ? ['no_secret', 'Kein Schlüssel hinterlegt'] : (($this->probe)($resolved) ?? [null, null]);

        $integration->recordCheck($code, $message);

        if ($actor !== null) {
            AuditLogger::record(event: 'integration.tested', actor: $actor, context: ['kind' => $integration->kind->value, 'status' => $integration->status->value]);
        }

        return $integration;
    }
}
