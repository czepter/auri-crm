<?php

namespace App\Crm\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One line of the Verlauf: an event, or several of one kind folded together. */
#[TypeScript]
class CaseHistoryRowData extends Data
{
    public function __construct(
        public string $key,
        public string $day,
        public string $kind,
        public string $label,
        public ?string $actor,
        public string $at,
        public bool $hasTime,
        public ?string $href,
        /** @var list<CaseHistoryItemData> */
        public array $items,
    ) {}
}
