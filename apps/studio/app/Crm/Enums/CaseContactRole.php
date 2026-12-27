<?php

namespace App\Crm\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A wedding has many people attached with different roles: the couple books, a
 * parent may pay, a planner needs the timeline. Modelling one Project with many
 * typed contacts — rather than a Client with a date field — is what lets
 * portrait and wedding work share a schema (vision §3.1).
 */
#[TypeScript]
enum CaseContactRole: string implements HasLabel
{
    case Primary = 'primary';
    case Partner = 'partner';
    case Payer = 'payer';
    case Planner = 'planner';
    case Vendor = 'vendor';

    /**
     * Who inherits the primary role without the studio choosing: the client's
     * side. A planner, a vendor or a typed role like „Trauredner" never does.
     *
     * @return list<string>
     */
    public static function clientSide(): array
    {
        return [self::Partner->value, self::Payer->value];
    }

    /** AURIC-363: ein getippter Vorschlag ist die bekannte Rolle, alles andere bleibt, wie es dasteht. */
    public static function normalize(string $role): string
    {
        $role = trim($role);
        $needle = mb_strtolower($role);

        foreach (self::cases() as $case) {
            if ($needle === $case->value || $needle === mb_strtolower($case->label())) {
                return $case->value;
            }
        }

        return $role;
    }

    /**
     * Der Hauptkontakt heißt technisch 'primary' und steht auf dem Bildschirm
     * als „Hauptkontakt“; beide Schreibweisen sind dieselbe Rolle.
     */
    public static function isPrimary(string $role): bool
    {
        return self::normalize($role) === self::Primary->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Primary => 'Hauptkontakt',
            self::Partner => 'Partner/in',
            self::Payer => 'Zahlt',
            self::Planner => 'Planung',
            self::Vendor => 'Dienstleister',
        };
    }
}
