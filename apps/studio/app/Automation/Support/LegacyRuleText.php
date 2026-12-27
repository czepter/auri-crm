<?php

namespace App\Automation\Support;

/**
 * A legacy rule text as workflow text: the greeting goes (the message block
 * writes its own) and each {{ merge field }} becomes the {Placeholder} that
 * resolves from the same data.
 */
class LegacyRuleText
{
    private const FIELDS = [
        'contact.name' => 'Vorname',
        'project.type' => 'Projekttyp',
        'project.name' => 'Projekt',
        'shoot.date' => 'Shooting-Datum',
        'invoice.dueOn' => 'Fälligkeit',
        'invoice.gross' => 'Betrag',
        'quote.validUntil' => 'Angebot gültig bis',
        'gallery.link' => 'Galerie-Link',
        'gallery.title' => 'Galerie',
        'gallery.expiresOn' => 'Galerie läuft ab',
        'studio.bankHolder' => 'Kontoinhaber',
        'studio.bankIban' => 'IBAN',
    ];

    /** The placeholders a team notice may carry (TEAM_PLACEHOLDERS in registry.ts). */
    private const TEAM = ['Fall-Link', 'Projekt', 'Projekttyp', 'Studio'];

    /** @throws UnmappableRule for a merge field without a placeholder */
    public function __invoke(string $text, bool $team = false): string
    {
        $text = preg_replace('/^(Hallo|Guten Tag)\s+\{\{\s*contact\.name\s*\}\},?\s*\n+/u', '', $text);

        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*)\s*\}\}/', function (array $match) use ($team) {
            $name = self::FIELDS[$match[1]] ?? null;

            if ($name === null || ($team && ! in_array($name, self::TEAM, true))) {
                throw new UnmappableRule("Feld {$match[1]} hat keinen Platzhalter");
            }

            return '{'.$name.'}';
        }, $text);
    }
}
