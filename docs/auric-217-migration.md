# AURIC-217 · Regeln in Workflows überführen: Migrationsplan

Stand 20.12.2026. Pfade relativ zu `apps/studio/`.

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

`studio_settings.scheduling_engine` mit `legacy` (Default), `shadow`, `engine`, dazu
`scheduling_cutover_at`. Ein Studio = eine Instanz (dormant tenancy), deshalb an
`StudioSettings` und nicht an einer `studios`-Tabelle. Nur der Command setzt den Wert.

| Zustand | Altsystem | migrierte Workflows |
|---|---|---|
| `legacy` | feuert wie heute | Modus `off`, keine Läufe |
| `shadow` | feuert und sendet | Läufe werden simuliert (`SimulateWorkflow`), Abweichungen im Bericht, keine Wirkung |
| `engine` | feuert nichts mehr | laufen im Modus, den die Regel hatte |

Der Claim in `FireAutomationRule` liest das Flag mit `FOR SHARE` in derselben Transaktion wie
den Insert in `automation_runs`. Der Cutover nimmt `FOR UPDATE` auf die Zeile. Ein Alt-Claim,
der vor dem Cutover begann, ist danach als `automation_runs` sichtbar. Ein Claim nach dem
Cutover sieht `engine` und tut nichts.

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
- `discarded`: Test-Altlast (Name „Neue Regel“, nie ausgelöst). Wird nicht migriert und
  bleibt in der Alt-Tabelle.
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

Im Cutover, pro Studio in einer Transaktion:

1. `studio_settings` `FOR UPDATE`, Flag `engine` setzen (Altsystem stoppen).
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
4. Wartende Entwürfe (`awaiting_approval`) bleiben, wo sie sind. Der Posteingang zeigt sie
   weiter, bis sie gesendet oder verworfen sind. Für ihre Instanz entsteht kein Lauf, weil
   Schritt 2 nur Instanzen ohne `automation_runs` nimmt.
5. Audit-Eintrag mit Zählung.

Der Bezug wird beim Aufwachen neu gelesen: `WorkflowAnchors` berechnet `wake_at` aus dem
aktuellen Shooting/Rate/Galerie, nicht aus dem migrierten Datum. Ein abgesagtes Shooting oder
eine bezahlte Rate beendet den Lauf, wie bei jedem anderen Lauf.

Doppelt-Sperre in beide Richtungen: Ein Lauf mit `dedupe_key = legacy:{key}` prüft vor seiner
Aktion, ob `automation_runs` mit diesem Schlüssel existiert, und überspringt dann. Ein Rollback
schreibt für jeden schon gesendeten oder entworfenen Legacy-Lauf eine `automation_runs`-Zeile
mit demselben Schlüssel, sodass das Altsystem ihn nicht noch einmal auslöst.

## Abgleich vorher/nachher

Der Bericht (`--dry-run` und nach `--apply`) zählt pro Regel: offene Instanzen, min/max
Auslösedatum, wartende Entwürfe, überfällige. Nachher: Läufe mit `legacy:`-Schlüssel, min/max
`wake_at`, Prüfliste. Die Zahl offener Instanzen muss der Zahl der Läufe plus „schon abgedeckt“
entsprechen, sonst bricht `--apply` ab und rollt zurück.

## Reihenfolge

1. `automations:migrate-rules --dry-run`: Bericht, 0 × `review`.
2. `--apply`: legt Mapping, eigene Workflows und neue Versionen an. Das Flag bleibt `legacy`.
3. `--shadow`: Flag `shadow`. Der Bericht vergleicht, was das Altsystem auslöst, mit dem, was
   die Workflows simulieren.
4. `--cutover`: nur, wenn 0 × `review` und der Abgleich stimmt. Schaltet auf `engine` und
   übernimmt die offenen Instanzen.
5. Erst Teststudio, dann 50mm. Auf Prod nur nach Trockenlauf gegen einen Prod-Snapshot und
   Christians Freigabe.

Ab `engine` zeigt Einstellungen › Automationen nur noch Workflows. Die alte Regelliste ist
weg, die Alt-Entwürfe bleiben im Posteingang. Alt-Code und Alt-Tabellen bleiben mindestens 14
Tage schreibgeschützt. Gelöscht wird in einem eigenen Ticket nach Christians Freigabe.

## Rollback

`automations:migrate-rules --rollback`, solange nötig:

- Flag zurück auf `legacy`.
- Offene Läufe mit `legacy:`-Schlüssel stoppen (Grund `rollback`).
- Für jeden dieser Läufe, der schon gesendet oder einen Entwurf erzeugt hat, eine
  `automation_runs`-Zeile mit dem Alt-Schlüssel schreiben (Sperre gegen erneutes Senden).
- Mapping, eigene Workflows und Versionen bleiben; ein neuer `--cutover` verwendet sie wieder.

## Kalender

Der Kalender-Baustein bekommt den optionalen Parameter `short_notice_days`. Fehlt er, gilt
`studio_settings.short_notice_days` (Default 14), damit jede veröffentlichte Version weiter
gleich läuft. Die Migration schreibt den aktuellen Studiowert in jeden Kalender-Knoten. Die
Einstellung „Kurzfristig unter (Tage)“ verschwindet von der Seite und steht im Editor am
Baustein.

## Modus und interne Schritte

Aufgaben, Hinweise ans Team und Notizen laufen auch in `paused` und bei „Alle Workflows
pausieren“. Nur Kundenkanäle halten an. `off` startet keinen Lauf.
