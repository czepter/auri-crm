<?php

namespace App\Integration\Data;

use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Models\StudioIntegration;
use Spatie\LaravelData\Data;

/** Masked: last4 and status, never ciphertext or key. */
class IntegrationStatusData extends Data
{
    /** @param array<string, mixed> $config */
    public function __construct(
        public string $kind,
        public bool $enabled,
        public bool $active,
        public string $status,
        public ?string $last4,
        public array $config,
        public ?string $checkedAt,
        public ?string $errorCode,
        public ?string $error,
    ) {}

    public static function fromModel(IntegrationKind $kind, ?StudioIntegration $integration, bool $configured): self
    {
        $status = $integration?->status ?? IntegrationStatus::Off;

        return new self(
            kind: $kind->value,
            enabled: (bool) $integration?->enabled,
            active: $configured && $integration?->enabled && $integration->hasSecret() && $status !== IntegrationStatus::Error,
            status: $status->value,
            last4: $integration?->secret_last4,
            config: $integration?->config ?? [],
            checkedAt: $integration?->status_checked_at?->toIso8601String(),
            errorCode: $integration?->status_error_code,
            error: $integration?->status_error,
        );
    }
}
