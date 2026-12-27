<?php

namespace App\Crm\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class CaseHistoryItemData extends Data
{
    public function __construct(
        public string $key,
        public string $label,
        public string $at,
        public bool $hasTime,
        public ?string $href,
    ) {}
}
