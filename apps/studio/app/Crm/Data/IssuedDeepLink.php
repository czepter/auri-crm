<?php

namespace App\Crm\Data;

use Carbon\CarbonImmutable;

final readonly class IssuedDeepLink
{
    public function __construct(
        public string $url,
        public CarbonImmutable $expiresAt,
    ) {}
}
