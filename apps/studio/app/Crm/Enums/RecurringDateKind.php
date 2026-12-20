<?php

namespace App\Crm\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The values are the yearly trigger anchors of resources/js/lib/workflow/registry.ts. */
#[TypeScript]
enum RecurringDateKind: string implements HasLabel
{
    case Wedding = 'wedding_date';
    case Birth = 'birth_date';

    public function label(): string
    {
        return match ($this) {
            self::Wedding => 'Hochzeitstag',
            self::Birth => 'Geburtstag',
        };
    }
}
