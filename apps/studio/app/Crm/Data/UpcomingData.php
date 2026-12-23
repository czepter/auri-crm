<?php

namespace App\Crm\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One dated thing a project is waiting on. The screen writes the sentence. */
#[TypeScript]
class UpcomingData extends Data
{
    public function __construct(
        public string $key,
        /** invoiceOverdue | invoiceUnsent | quoteExpiring | task | shoot */
        public string $kind,
        public ?string $title,
        public string $date,
        public bool $overdue,
        // Days past the date; 0 while nothing is late.
        public int $days,
        public ?int $amount,
        public string $href,
    ) {}
}
