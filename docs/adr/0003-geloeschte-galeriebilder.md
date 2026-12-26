# Gelöschte Galeriebilder

Status: angenommen, 2026-12-26 (AURIC-440). Die Nummer kann sich ändern, wenn der ADR mit AURIC-409 gebündelt wird.

## Kontext

Löschen und Ersetzen setzten nur `assets.removed_from_draft_at`. Ältere Fassungen und ihre ZIPs blieben unverändert, die Objekte im Speicher.

## Entscheidung

- Ein Bild ist zurückgehalten, wenn es entfernt ist und die aktuelle Fassung seinen Schlüssel nicht führt. Jede Auslieferung prüft das gegen die Datenbank, unabhängig davon, ob schon gelöscht wurde.
- Bis zum nächsten Veröffentlichen sehen Kunden das Bild weiter. Der Löschdialog sagt das.
- Ein Job löscht nach dem Commit Original, Derivate, verkleinerte Fassungen und die ZIPs, zweimal: ein laufender Abruf kann danach noch eine Fassung schreiben.
- ZIPs einer Fassung mit dem Bild sind gesperrt, ihre Objekte fallen.
- Keine Migration: `removed_from_draft_at` und das JSON der Fassungen tragen alles.
- `galleries:removed-images` listet Altfälle und löscht nur mit `--delete`.

## Offen

- Dieselben Bytes erneut hochzuladen trifft per Prüfsumme die entfernte Zeile und holt das Bild nicht zurück. Das war schon vorher so.
- Studio-Exporte von vor dem Löschen enthalten das Bild, bis sie ablaufen.
