# ADR-0004: Zahlungen je Angebot

Status: angenommen, 2026-12-26 (AURIC-444)

## Kontext

Ein Projekt kann mehrere angenommene Angebote haben, sein Zahlungsplan kannte
nur eines. Raten weiterer Angebote fehlten, und Steuer, Positionen und Abzüge
einer Rechnung kamen vom zuletzt angenommenen Angebot.

## Entscheidung

Es bleibt bei einem Plan je Projekt. Seine Raten gehören über
`payment_installments.quote_id` zu einem Angebot. Alle Raten eines Angebots
bilden eine Gruppe; die letzte lebende Rate der Gruppe ist ihre
Schlussrechnung.

Alte Raten ohne `quote_id` gehören zum Angebot, wenn das Projekt genau ein
angenommenes eigenes hat. Bei mehreren ist die Zuordnung unklar: Diese Raten
bilden eine eigene Gruppe und werden nicht nachträglich zugeordnet.

Drei Spalten kommen hinzu, alle additiv und ohne Backfill:

- `quotes.payments_waived_at`: Für das Angebot sind keine Raten nötig.
- `invoices.was_final`: wurde als Schlussrechnung gestellt. Aus den Raten
  abgeleitet würde nach einem Storno mit Wegfall eine Anzahlung nachträglich
  zur Schlussrechnung. Null heißt: vor dem Update gestellt.
- `invoices.confirmed_deviation`: der mit „Passt so“ bestätigte Unterschied
  zwischen Schlussrechnung und Angebot in Cent.

## Folgen

- Ein angenommenes Angebot bleibt unveränderlich, außer in
  `payments_waived_at`.
- Rechnungen ohne `was_final` werden weiter aus dem heutigen Stand der Raten
  dargestellt.
