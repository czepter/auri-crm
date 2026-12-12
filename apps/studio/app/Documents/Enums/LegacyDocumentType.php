<?php

namespace App\Documents\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum LegacyDocumentType: string
{
    case Invoice = 'invoice';
    case Quote = 'quote';
    case CreditNote = 'credit_note';
    case Contract = 'contract';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Invoice => 'Rechnung',
            self::Quote => 'Angebot',
            self::CreditNote => 'Gutschrift',
            self::Contract => 'Vertrag',
            self::Other => 'Sonstiges',
        };
    }
}
