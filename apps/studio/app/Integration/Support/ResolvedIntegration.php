<?php

namespace App\Integration\Support;

use App\Integration\Enums\IntegrationKind;

/** Holds a decrypted key in memory; never serialised, dumped or logged. */
final class ResolvedIntegration
{
    /** @param array<string, mixed> $config */
    public function __construct(
        public readonly IntegrationKind $kind,
        public readonly bool $enabled,
        public readonly array $config,
        #[\SensitiveParameter] private readonly string $secret,
    ) {}

    public function secret(): string
    {
        return $this->secret;
    }

    public function __debugInfo(): array
    {
        return ['kind' => $this->kind, 'enabled' => $this->enabled, 'config' => $this->config, 'secret' => '[Filtered]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A resolved integration is not serialisable.');
    }
}
