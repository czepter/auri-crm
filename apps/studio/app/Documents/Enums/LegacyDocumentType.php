<?php

namespace App\Documents\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum LegacyDocumentType: string
{
    case Contract = 'contract';
    case Other = 'other';

    /** The admin path segment the type is filed under: /{section}/dokumente. */
    public function section(): string
    {
        return match ($this) {
            self::Contract => 'vertraege',
            self::Other => 'kontakte',
        };
    }

    /** The folder of the studio export. */
    public function folder(): string
    {
        return match ($this) {
            self::Contract => 'vertraege',
            self::Other => 'dokumente',
        };
    }

    public static function forSection(string $section): self
    {
        return array_find(self::cases(), fn (self $type) => $type->section() === $section) ?? abort(404);
    }

    /** @return list<string> */
    public static function sections(): array
    {
        return array_map(fn (self $type) => $type->section(), self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::Contract => 'Vertrag',
            self::Other => 'Sonstiges',
        };
    }
}
