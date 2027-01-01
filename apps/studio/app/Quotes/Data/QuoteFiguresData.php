<?php

namespace App\Quotes\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** ADR-0006: every amount a quote screen shows, computed once on the server. */
#[TypeScript]
class QuoteFiguresData extends Data
{
    /**
     * @param  list<int>  $lines  per position, after its own discount
     * @param  list<int>  $shown  per position as the client reads it, a hidden discount folded in
     * @param  list<array{rate: int, net: int, vat: int}>  $vatLines
     * @param  list<array{label: string, amount: int}>  $stages
     * @param  array{min: int, preselected: int, max: int}  $span
     * @param  array<string, int>  $groups
     */
    public function __construct(
        public array $lines,
        public array $shown,
        public int $subtotal,
        public int $discountAmount,
        public int $net,
        public array $vatLines,
        public int $vatAmount,
        public int $gross,
        public int $timeAmount,
        public int $hourlyRate,
        public array $stages,
        public array $span,
        public array $groups = [],
    ) {}
}
