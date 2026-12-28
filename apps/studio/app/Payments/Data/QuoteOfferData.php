<?php

namespace App\Payments\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** An accepted quote rates can still be added for. */
#[TypeScript]
class QuoteOfferData extends Data
{
    public function __construct(
        public string $id,
        public ?string $number,
        public int $gross,
        public bool $invoiced,
        public int $billed = 0,
        public int $open = 0,
    ) {}
}
