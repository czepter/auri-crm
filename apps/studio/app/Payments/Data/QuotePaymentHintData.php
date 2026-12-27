<?php

namespace App\Payments\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** AURIC-444: without quoteId the existing rates could belong to several quotes. */
#[TypeScript]
class QuotePaymentHintData extends Data
{
    public function __construct(
        public ?string $quoteId,
        public ?string $number,
        public ?int $amount,
        public bool $timeByHand,
    ) {}
}
