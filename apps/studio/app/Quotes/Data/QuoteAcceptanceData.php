<?php

namespace App\Quotes\Data;

use App\Quotes\Models\QuoteAcceptance;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class QuoteAcceptanceData extends Data
{
    public function __construct(
        public string $at,
        public ?string $ip,
        public ?string $userAgent,
        public ?string $signature,
        public string $number,
        public int $revision,
        public string $via,
    ) {}

    public static function fromModel(QuoteAcceptance $acceptance): self
    {
        return new self(
            at: $acceptance->accepted_at->toIso8601String(),
            ip: $acceptance->ip,
            userAgent: $acceptance->user_agent,
            signature: $acceptance->signature_name,
            number: $acceptance->quote_number,
            revision: $acceptance->revision,
            via: $acceptance->via,
        );
    }
}
