<?php

namespace App\Crm\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class CaseHistoryData extends Data
{
    public function __construct(
        /** @var list<CaseHistoryRowData> */
        public array $rows,
        public ?string $next,
    ) {}
}
