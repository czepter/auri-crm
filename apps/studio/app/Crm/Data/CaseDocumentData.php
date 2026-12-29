<?php

namespace App\Crm\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class CaseDocumentData extends Data
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $title,
        public string $status,
        public ?string $viewedAt,
        public ?string $lastViewedAt,
        public int $viewCount,
        public string $href,
        public ?int $answeredCount = null,
        public ?int $questionCount = null,
    ) {}
}
