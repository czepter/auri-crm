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

    /** The admin path segment the type is filed under: /{section}/archiv. */
    public function section(): string
    {
        return match ($this) {
            self::Invoice, self::CreditNote => 'rechnungen',
            self::Quote => 'angebote',
            self::Contract => 'vertraege',
            self::Other => 'dokumente',
        };
    }

    /** @return list<string> */
    public static function sections(): array
    {
        return array_values(array_unique(array_map(fn (self $type) => $type->section(), self::cases())));
    }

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
