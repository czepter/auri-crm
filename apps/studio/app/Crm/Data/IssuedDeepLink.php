<?php

namespace App\Crm\Data;

use Carbon\CarbonImmutable;

final readonly class IssuedDeepLink
{
    public function __construct(
        public string $url,
        public CarbonImmutable $expiresAt,
    ) {}

    /** The one sentence every mail uses, so mail, page and behaviour name the same date. */
    public function validityLine(): string
    {
        return "Der Link gilt bis {$this->expiresAt->format('d.m.Y')}.";
    }
}
