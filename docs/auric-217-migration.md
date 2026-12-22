# AURIC-217 · Regeln in Workflows überführen: Migrationsplan

Stand 22.12.2026. Pfade relativ zu `apps/studio/`. Die Abschnitte zum Altsystem beschreiben den
Stand bis v0.26.0; seit AURIC-226 ist es entfernt.

## Was das Altsystem wirklich speichert

- `automation_rules`: 17 Standardregeln aus `config/automation.php` (Schlüssel `key`) plus eigene
  Regeln des Studios (`key` null).
- `automation_runs`: eine Zeile pro Auslösung, `unique(tenant_id, idempotency_key)`,
  Schlüssel = sha256(Regel | Anker-Typ | Anker-ID | Auslösedatum).
- Geplante Alt-Nachrichten mit `due_at` gibt es nicht. `SweepDateOffsetAutomationRules` läuft
  täglich um 00:00 Studiozeit und berechnet die Fälligkeiten des Tages aus den Regeln
  (`whereDate = heute ± Offset`). Ereignisregeln feuern synchron im Listener
  `FireAutomationRulesForEvent`.
- Kundennachrichten verschickt das Altsystem nie direkt. Sie bleiben als `automation_runs`
  im Status `awaiting_approval` im Posteingang liegen, bis jemand sie sendet.

Also besteht „bereits geplant“ aus zwei Arten:

1. **Wartende Entwürfe**: `automation_runs.status = awaiting_approval`.
2. **Offene Instanzen**: Anker mit Auslösedatum ≥ morgen, für die noch kein `automation_runs`
   existiert. Sie sind nirgends gespeichert und werden bei der Migration berechnet, mit
   demselben Query wie im Sweep, nur über ein Datumsfenster statt eines Tages.

## Umschalter

Keiner mehr. Die Release-Migration `2026_12_22_090000_retire_legacy_automation_rules` stellt beim
`php artisan migrate --force` um (Dienst `migrate`), in einer Transaktion. Steht das Studio noch
auf `legacy` oder `shadow`, migriert sie die Regeln und übernimmt die offenen Instanzen.

Sie bricht mit „AURIC-226: Umstellung nicht bereit:“ und der Liste der Gründe ab, ohne etwas zu
ändern. Die App-Container starten dann nicht. Gründe:

- eine Regel mit `review`, mit Hinweistext,
- eine deaktivierte Regel, deren Standardschritt läuft,
- Regel-Entwürfe im Posteingang: im alten Release senden oder verwerfen.

Standard-Workflows bleiben aus. Aktive Regeln, deren Workflow aus ist, stehen im Deploy-Log und
unter Einstellungen › Protokoll („Umstellung: Regeln ohne aktiven Workflow“). Nach dem Release
prüft Christian diesen Eintrag und schaltet die genannten Workflows selbst ein.

## Mapping Regel → Workflow-Schritt

Mapping-Tabelle `legacy_rule_migrations` (`tenant_id`, `automation_rule_id`,
`workflow_definition_id`, `workflow_version_id`, `node_ids`, `outcome`, `checksum`,
`migrated_at`), `unique(tenant_id, automation_rule_id)`. `checksum` ist der Hash der Regelspalten
beim Migrieren. Ein zweiter Lauf mit gleicher Checksumme ist ein No-op, eine geänderte Regel
wird im Bericht als `changed_since_migration` gemeldet.

„Unverändert“ heißt: alle Spalten gleich dem Eintrag in `config/automation.php` im Register
des Studios. Ergebnis (`outcome`) pro Regel:

- `covered`: unverändert und mit Gegenstück. Der Standardschritt bleibt, wie er ist.
- `replaced`: angepasst und mit Gegenstück. Die Anpassung ersetzt den Schritt in einer neuen,
  veröffentlichten Version des Studio-Workflows: Text in `subject`/`body`, Offset in
  `amount` des Warte-Knotens direkt davor. Das geht nur, wenn dieser Warte-Knoten allein zu
  dem Schritt gehört und die Reihenfolge der Wartezeiten erhalten bleibt. Sonst `review`.
- `own`: kein Gegenstück. Ein eigener Workflow, 1:1 aus der Regel gebaut: Trigger, Warten
  (`relative_date` bzw. Ereignis), optional Verzweigung für Bedingung/Projekttyp, Aktion.
  Name = Regelname. Blockiert den Umschalter nicht.
- `inactive`: Regel deaktiviert. Mit Gegenstück: `inactive`, solange der Standard-Workflow aus ist;
  läuft er, `review` (das Studio entscheidet). Ohne: eigener Workflow im Modus `off`.
- `discarded`: Test-Altlast (Name „Neue Regel“, nie ausgelöst). Wird nicht migriert.
- `review`: nicht eindeutig umsetzbar (unbekannter Platzhalter, Offset bricht die Reihenfolge,
  deaktivierte Regel mit aktivem Gegenstück). Blockiert den Umschalter, bis es 0 sind.

Gegenstücke der Standardregeln:

| Regel | Workflow · Schritt | Abweichung Standard |
|---|---|---|
| inquiry-first-reply | anfrage · `eingang*` | Text je Kalenderergebnis |
| shoot-reminder-7-days-before | vorbereitung · `woche` | keine |
| packing-list | vorbereitung · `packen` | keine |
| quote-follow-up | angebot · `erinnerung` | 3 statt 7 Tage vor Ablauf |
| questionnaire-before-wedding | fragebogen · `erinnerung` | nach Freigabe 6 Wochen vorher statt 30 Tage |
| installment-due-soon | zahlungen · `erinnerung` | 3 statt 7 Tage vor Fälligkeit |
| review-request | lieferung · `bitte`, `bitte_spaet` | ab Galerie statt ab „geliefert“ |
| wedding-anniversary | hochzeitstag · `glueckwunsch_1` | jährlich statt einmal |
| booking-confirmation | buchung · `danke` | ab Angebotsannahme statt Buchung |
| quote-no-reply, -second, -third | eigener Workflow | – |
| gallery-expiry-soon, album-print-hint | eigener Workflow | – |
| crew-briefing-day-before, inquiry-unanswered | eigener Workflow (Hinweis an Team) | Crew-Empfänger wird Studio-Team |
| archive-reminder | eigener Workflow (Aufgabe) | – |

Platzhalter: `{{ contact.name }}` und die Grußzeile fallen weg (der Nachrichten-Baustein setzt die
Anrede selbst), die übrigen `{{ … }}` werden auf die Workflow-Platzhalter abgebildet.
Ein Feld ohne Gegenstück macht die Regel zu `review`.

## Übernahme bereits geplanter Nachrichten

In der Release-Migration, in einer Transaktion:

1. `studio_settings` `FOR UPDATE` (hält Alt-Claims des laufenden alten Releases an).
2. Offene Instanzen berechnen (Auslösedatum ≥ morgen, Fenster bis 400 Tage):
   - Regel `own`/`replaced`: einen Lauf des Ziel-Workflows anlegen, der am Warte-Knoten des
     Schritts steht, `dedupe_key = legacy:{idempotency_key}`. Der bestehende Unique-Index
     `workflow_runs_dedupe_unique` hält das, `createOrFirst` macht den zweiten Lauf zum No-op.
   - Regel `covered`: hat der Fall schon einen offenen Lauf des Ziel-Workflows, nichts tun.
     Sonst wie oben einen Lauf am Warte-Knoten anlegen.
3. Auslösedatum < heute und kein `automation_runs`: überfällig. Wird nie gesendet,
   sondern als `automation_runs` mit Status `skipped` und `error = cutover_overdue` gespeichert
   und in der Prüfliste des Studios gezeigt. Wegen des täglichen Sweeps um 00:00 ist „heute“
   immer schon geclaimt.
4. Wartende Regel-Entwürfe (`awaiting_approval`) brechen die Migration ab. Entwürfe für
   Zahlungserinnerungen bleiben in `automation_runs` und im Posteingang.
5. Audit-Eintrag mit Zählung.

Der Bezug wird beim Aufwachen neu gelesen: `WorkflowAnchors` berechnet `wake_at` aus dem
aktuellen Shooting/Rate/Galerie, nicht aus dem migrierten Datum. Ein abgesagtes Shooting oder
eine bezahlte Rate beendet den Lauf, wie bei jedem anderen Lauf.

## Abgleich

Geht die Zahl offener Instanzen nicht in Läufen plus „schon abgedeckt“ plus überfällig auf,
bricht die Migration ab.

## Export

Vor dem Löschen schreibt die Migration `automation_rules`, `automation_runs` und
`legacy_rule_migrations` als JSON in die Tabelle `auric_226_export` und nach
`storage/app/private/exports/auric-226-legacy-rules-<Zeit>.json`. Der Dienst `migrate` hat kein
Volume, auf Prod zählt die Tabelle. Sie enthält Mailtexte und wird bei einer Kontaktlöschung
nicht bereinigt.

Danach sind `automation_rules`, `legacy_rule_migrations`, `automation_runs.automation_rule_id`
und `studio_settings.scheduling_engine` weg. Die Liste „nicht gesendet“ bleibt.

Ein Rollback gibt es nicht.

## Kalender

Der Kalender-Baustein bekommt den optionalen Parameter `short_notice_days`. Fehlt er, gilt
`studio_settings.short_notice_days` (Default 14), damit jede veröffentlichte Version weiter
gleich läuft. Die Migration schreibt den aktuellen Studiowert in jeden Kalender-Knoten. Die
Einstellung „Kurzfristig unter (Tage)“ verschwindet von der Seite und steht im Editor am
Baustein.

## Modus und interne Schritte

Aufgaben, Hinweise ans Team und Notizen laufen auch in `paused` und bei „Alle Workflows
pausieren“. Nur Kundenkanäle halten an. `off` startet keinen Lauf.
