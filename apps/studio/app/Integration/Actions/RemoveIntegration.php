<?php

namespace App\Integration\Actions;

use App\Enums\Capability;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Models\StudioIntegration;
use App\Models\User;
use App\Support\AuditLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RemoveIntegration
{
    public function __invoke(?User $actor, IntegrationKind $kind): void
    {
        if (! ($actor?->can(Capability::ManageSettings->value) ?? false)) {
            throw new HttpException(403);
        }

        StudioIntegration::query()->where('kind', $kind)->delete();

        AuditLogger::record(event: 'integration.removed', actor: $actor, context: ['kind' => $kind->value]);
    }
}
