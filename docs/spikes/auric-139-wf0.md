# AURIC-139 · WF-0 Spike: Bestandscode und Zuordnung von Kundenantworten

Epic AURIC-138. Stand: Branch `spike/auric-139-wf0`, Basis `dev` @ e5f259ed, 19.12.2026.
Kein Produktionscode geändert. Messung: `spikes/auric-139/ReplyMatchingSpikeTest.php`,
Ergebnis: `spikes/auric-139/results.md`. Pfade relativ zu `apps/studio/`, wenn nicht anders angegeben.

## Kurzfassung

- Auri hat schon eine kleine Regel-Engine (E-08, `app/Automation`): Ereignis- und Datumsregeln,
  Bedingungen, Entwürfe zur Freigabe, Idempotenz per Unique-Key. Die Workflow-Engine sollte
  darauf aufbauen, nicht daneben.
- Geplante Nachrichten gibt es (`messages.scheduled_for` + verzögerter Redis-Job). Sie hängen
  allein am Redis-Job, es gibt keinen Nachlauf, falls der Job verloren geht.
- Scheduler (`schedule:work`) und Worker (Horizon/Redis) laufen in Coolify als eigene Container.
  Exactly-once gibt es nur für Automationsläufe (Unique-Constraint), Mailversand ist at-least-once.
- Von elf Ereignissen existieren vier als Domain-Event, fünf nur als Zustand/Benachrichtigung,
  zwei gar nicht (Album bestellt als Ereignis, Gutschein).
- Zuordnung eingehender Mails: **13 von 26 (50 %)** heute, **23 von 26 (88 %)** mit dem
  Prototyp aus Abschnitt 6. Dabei ein echter Bug gefunden: jede reine HTML-Mail wirft eine
  Ausnahme und geht verloren.
- Rollen: ja (Admin = Inhaber, Manager, Mitwirkender, Leser). Gutscheine: nein.

## 1. Geplante Nachrichten

Es gibt sie, für Staff-Antworten in einer Konversation (E-13).

- Schema: `messages.scheduled_for` (`timestampTz`, nullable),
  `database/migrations/2026_08_15_000800_add_scheduled_for_to_messages_table.php:21`.
  Zustellstatus in `messages.delivery_state` und `messages.email_message_id`,
  `database/migrations/2026_08_15_000500_add_email_delivery_to_messages_table.php:31`.
- Anlegen: `PostMessage` legt die Zeile an und dispatcht
  `SendScheduledMessage::dispatch(...)->delay($scheduledFor)`,
  `app/Engagement/Actions/PostMessage.php:56-58`.
- Ausführen: der Job lädt die Zeile neu und sendet nur, wenn sie noch existiert, noch nicht
  gesendet ist und `scheduled_for` dem Dispatch-Zeitpunkt entspricht,
  `app/Engagement/Jobs/SendScheduledMessage.php:35-47`. Verschieben dispatcht einen neuen Job,
  der alte verfällt.
- Abbrechen: Zeile löschen, nur solange `delivery_state` null ist,
  `app/Engagement/Http/Controllers/ThreadController.php:75-82`. Im MCP:
  `cancel_scheduled_message` → `DELETE /messages/{message}`,
  `app/Integration/Mcp/Tools/MessageTools.php:37-47`.

Grenzen für die Engine:

- Die Fälligkeit lebt nur als verzögerter Job in Redis. Geht Redis-Inhalt verloren, wird nie
  gesendet; nichts sucht fällige, ungesendete Zeilen nach.
- Prüfen und Senden sind nicht gesperrt (`SendScheduledMessage.php:39-47`): zwei Jobs für
  denselben Zeitpunkt (verschoben A→B→A) können beide senden.
- Nur Konversationsnachrichten. Für Automationen, Angebote oder Rechnungen gibt es keine
  geplante Variante.

## 2. Scheduler, Worker, Exactly-once

- Coolify: `horizon` (`php artisan horizon`, `docker-compose.coolify.yml:175-178`) und
  `scheduler` (`php artisan schedule:work`, `docker-compose.coolify.yml:229-232`) sind eigene
  Container. Queue ist Redis (`docker/app/Dockerfile:147`), Supervisoren pro Queue in
  `config/horizon.php:210-246` (`mail`: `tries` 3, `config/horizon.php:226-236`).
- Lokal (`docker-compose.yml:104-152`) gibt es nur den `worker` mit Horizon, keinen Scheduler.
- Kein BullMQ, kein pg-boss, kein Cron im Container. Zeitpläne in
  `routes/console.php:30-70` (Tagesläufe in Studiozeit) und `bootstrap/app.php:80-105`
  (Datumsregeln täglich, IMAP-Abruf `mail:poll-inbound` jede Minute mit `withoutOverlapping`).
- Mandanten: Tenancy ist „schlafend“, eine Instanz = ein Studio (`docs/architecture.md:175-179`).
  Die Läufe kennen keinen Mandanten-Loop.

Exactly-once heute:

- Automationsläufe: Claim-Zeile zuerst, geschützt durch
  `unique(tenant_id, idempotency_key)` (`database/migrations/2026_08_10_000100_create_automation_runs_table.php:38`),
  Key = Regel + Anker + Auslösedatum (`app/Automation/Models/AutomationRun.php:113-121`),
  Race über `UniqueConstraintViolationException` (`app/Automation/Actions/FireAutomationRule.php:75-93`).
  Das ist exactly-once für den *Lauf*, der Versand danach ist at-least-once
  (Mail-Job mit 3 Versuchen).
- Eingehende Mail: idempotent über `unique(tenant_id, message_id)`
  (`database/migrations/2026_08_15_000600_create_inbound_messages_table.php:57`) plus Vorab-Check
  (`app/Engagement/Actions/IngestInboundMessage.php:77-83`).
- Geplante Nachricht: Stale-Check im Job, ohne Sperre (siehe 1).

Risiken für die Engine:

- Datumsregeln matchen das Zieldatum exakt (`whereDate('due_on', $day)`,
  `app/Automation/Actions/SweepDateOffsetAutomationRules.php:86-100`). Fällt ein Tageslauf aus,
  sind die Auslöser dieses Tages verloren, es gibt kein Nachholen.
- Domain-Events werden innerhalb der Transaktion dispatcht (z. B. `LeadCaptured`,
  `app/Crm/Actions/CaptureInquiry.php:44,131`), der Wildcard-Listener
  (`app/Providers/AppServiceProvider.php:258`) läuft synchron, und Mail-Jobs werden ohne
  `afterCommit` dispatcht (`app/Notifications/Transports/MailTransport.php:32`,
  `config/queue.php:75`). Ein Rollback nach dem Dispatch hinterlässt eine Mail ohne Daten.

## 3. Ereignisse

| Ereignis | Existiert? | Wo es entsteht | Was fehlt |
|---|---|---|---|
| Anfrage eingegangen | Domain-Event `LeadCaptured` | `app/Crm/Actions/CaptureInquiry.php:131`, Portal-Anfrage `app/Portal/Actions/RequestService.php:101`; Datumsanker `InquiryCaptured` (`app/Automation/Enums/AutomationAnchor.php:50`) | Event feuert in der Transaktion (siehe 2). Sonst vollständig. |
| Angebot gesendet | Zustand, kein eigenes Event | `quotes.sent_at` in `app/Quotes/Actions/MarkQuoteSent.php:57`; indirekt `LeadStageChanged` über `reach()` (`:70`, `app/Crm/Actions/AdvanceLeadStage.php:43-51,135`); Datumsanker `QuoteSent` | `LeadStageChanged` kommt nur, wenn der Lead die Stufe noch nicht erreicht hat, also nicht bei Folgeangeboten oder Revisionen. Eigenes Event `QuoteSent` fehlt. |
| Angebot angenommen | Zustand + Studio-Benachrichtigung | `app/Quotes/Actions/AcceptQuote.php:94` (Status), `:130` (`reach` → ggf. `LeadStageChanged`), `:138` (`QuoteAccepted` an Studio) | Eigenes Event fehlt. Buchung ist getrennt: `CaseBooked` (`app/Crm/Actions/BookCase.php:97`), `ContractSigned` (`app/Contracts/Actions/SignContract.php:76`). |
| Fragebogen freigegeben | Zustand + Kundenmail | `form_instances.shared_at`, `app/Crm/Http/Controllers/FormInstanceController.php:150`; Mail `QuestionnaireShared` | Event fehlt. |
| Fragebogen ausgefüllt | Nein, nur „Antworten geändert“ | `app/Portal/Http/Controllers/QuestionnaireController.php:122-134`: Benachrichtigung bei jeder Änderung, ausdrücklich ohne Abgabezustand. Bedingung `QuestionnaireOpen` liest offene Kundenaufgaben (`app/Automation/Support/AutomationConditions.php:39-42`) | Abgabezustand („eingereicht“) und Event. Ohne ihn kann die Engine „ausgefüllt“ nur über die Kundenaufgabe erkennen. |
| Shooting-Datum | Zustand + Datumsanker | `shoots.date`; Anker `PerShoot`/`PrimaryShoot` (`AutomationAnchor.php:21-22`); Statuswechsel `ShootStatusChanged`/`ShootCancelled` (`app/Crm/Actions/AdvanceShootStatus.php:77,113`) | Hochzeitstag = Datum des Haupttermins, kein eigenes Feld. |
| Shooting verschoben | Nur Model-Hook | `Shoot::saved` + `wasChanged('date')` → `RescheduleAnchoredTasks` (`app/Providers/AppServiceProvider.php:239-243`); Änderung durch Kunde im Portal mit Audit und Konversationszeile (`app/Portal/Actions/UpdateCaseDetails.php:14-25`) | Event `ShootRescheduled` mit altem und neuem Datum. Datumsregeln greifen am neuen Datum von selbst, weil der Idempotenz-Key das Auslösedatum enthält. |
| Galerie veröffentlicht | Kundenmail, kein Event | `app/Gallery/Actions/PublishGallery.php:32-48` (`GalleryPublished`); Anker `GalleryExpiry`, `Delivered`; Bedingung `GalleryUnopened` | Event fehlt. |
| Rate fällig / bezahlt | Ja | Anker `InstallmentDue`; `InstallmentOverdue` (`app/Payments/Actions/DetectOverdueInstallments.php:184`); `InstallmentPaid` (`app/Payments/Actions/MarkInstallmentPaid.php:102`); Mahnentwürfe `app/Automation/Actions/DraftPaymentReminders.php` | Event für „Zahlung zurückgenommen“ (`UndoInstallmentPayment`) fehlt. |
| Nachricht eingegangen | Studio-Benachrichtigung, kein Event | `PostMessage` → `ClientMessagePosted` (`app/Engagement/Actions/PostMessage.php:59-62`), Quelle Portal oder zugeordnete Mail (`IngestInboundMessage.php:190`) | Event fehlt. Mails in der Triage lösen gar nichts aus. Kernvoraussetzung für den Antwort-Stopp. |
| Album bestellt | Nein | Albumauswahl gesendet erzeugt nur eine Aufgabe (`app/Gallery/Actions/SendGalleryList.php:22-35`); Album-Paket im Portal angefragt läuft als normale Anfrage (`RequestService.php:36-38,101`) | Bestellbegriff und Event. Fachlich zu klären: was heißt „bestellt“? |
| Hochzeitsdatum (Jahrestag) | Teilweise | Datum = Haupttermin. Datumsregeln kennen nur festen Tagesversatz (`SweepDateOffsetAutomationRules.php:72-77`) | Jährliche Wiederholung fehlt. |
| Gutschein | Nein | Nur Rabatte auf Angebots-/Rechnungspositionen (`database/migrations/2026_08_09_001900_add_discount_to_quote_items_table.php`, `..._002000_add_discount_and_net_to_quotes_table.php`) | Ganzes Modell: Gutschein, Code, Wert, Ablaufdatum, Einlösung. |

## 4. Zuordnung eingehender Mails

### Wie es heute läuft

- Zwei Adapter, ein Ingest: IMAP-Abruf jede Minute (`app/Engagement/Console/Commands/PollInboundMailbox.php`)
  und Webhook `POST /api/mail/eingang` (`routes/api.php:73`). Beide → `IngestInboundMessage`.
- Empfänger: zuerst `Delivered-To`, dann `X-Original-To`, dann `To`, jeweils nur der *erste*
  Header (`app/Engagement/Support/InboundMimeMessage.php:84-89,135-150`).
- Adresse muss zu einem Studio gehören, sonst Abweisung ohne Speicherung
  (`app/Engagement/Support/InboundRecipient.php:41-69`, `IngestInboundMessage.php:65-69`).
  Der IMAP-Abruf löscht abgewiesene Mails (`PollInboundMailbox.php:88-96`).
- Zuordnung nur über **Reply-To-Token** `t.<thread>.<hmac>@…` (`app/Engagement/Support/InboundAddress.php:91-123`)
  **und** Absender = Kontakt, der schon Teilnehmer des Threads ist (`IngestInboundMessage.php:175-188`),
  **und** `dmarc=pass` (`:139-152`). Alles andere landet in der Triage.
- **Message-ID / In-Reply-To / References werden nicht ausgewertet.** Ausgehend wird eine
  Message-ID gesetzt und gespeichert (`app/Engagement/Actions/SendStaffReply.php:53`,
  `app/Engagement/Support/MessageIdentifier.php:21-24`), eingehend liest niemand sie.
- Das Token trägt nur die Staff-Antwort aus der Konversation (`SendStaffReply.php:59-64`).
  Alle anderen Kundenmails (Angebot, Rechnung, Galerie, Fragebogen, Automationsentwürfe
  `app/Automation/Http/Controllers/AutomationDraftController.php:68`) gehen mit der
  Studio-Reply-To aus den Einstellungen raus (`app/Concerns/AppliesStudioMailIdentity.php:27-29`).
  Ist das die eigene Studioadresse, kommt die Antwort nie bei Auri an.
- Ein Thread gehört höchstens zu einem Fall (`threads.case_id`, nullable). Zwei Fälle desselben
  Kontakts trennt das Token sauber.

### Messung

26 synthetische Antworten, Personen und Adressen erfunden (`example.test`). Jede Mail läuft
als Roh-MIME durch `InboundMimeMessage::fromRaw` und den echten `IngestInboundMessage` gegen
eine Test-Datenbank. Aufbau: Lena mit zwei Fällen (A, B) und je einem Thread; Partner Max am
Fall A, aber nicht im Thread; Jana mit einem Fall (D); Erik mit einem Fall ohne Thread-Zugang;
ein Thread ohne Fall.

„Treffer“: richtiger Fall, oder bei *triage* kein Fall, oder bei *ignoriert* keine Zuordnung
(eine Abwesenheitsnotiz darf den Antwort-Stopp nicht auslösen). Die Spalte „Prototyp“ ist die
Zuordnung aus Abschnitt 6, als Funktion im Spike-Test.

| # | Fall | erwartet | heute | Treffer heute | Prototyp | Treffer Prototyp |
|---|---|---|---|---|---|---|
| 01 | Antwort auf Studio-Nachricht, mit Zitat | A | A | ja | A | ja |
| 02 | Antwort ohne Betreff | A | A | ja | A | ja |
| 03 | Antwort nur als HTML | A | Fehler, Mail verloren | **nein** | A | ja |
| 04 | Adresse vom Provider in Großbuchstaben umgeschrieben | A | A | ja | A | ja |
| 05 | Absender in anderer Schreibweise (Lena@Example.TEST) | A | A | ja | A | ja |
| 06 | Zweiter Fall desselben Kontakts (Antwort in Fall B) | B | B | ja | B | ja |
| 07 | Allen antworten, Fall-Adresse in To, weitere in Cc | A | A | ja | A | ja |
| 08 | Doppelte Zustellung (gleiche Message-ID) | A, einmal | A, einmal | ja | A | ja |
| 09 | Antwort von zweiter Adresse der Kundin | triage | triage (sender_not_participant) | ja | triage | ja |
| 10 | Partner antwortet (Kontakt am Fall, nicht im Thread) | A | triage (sender_not_participant) | **nein** | A | ja |
| 11 | Plus-Adresse (lena+hochzeit@) | A | triage (sender_not_participant) | **nein** | A | ja |
| 12 | Fremder Kontakt schreibt an Fall-Adresse | triage | triage | ja | triage | ja |
| 13 | Abwesenheitsnotiz mit Auto-Submitted | ignoriert | A | **nein** | ignoriert | ja |
| 14 | Abwesenheitsnotiz nur mit X-Autoreply | ignoriert | A | **nein** | ignoriert | ja |
| 15 | Unzustellbar-Meldung (mailer-daemon) | ignoriert | triage | ja | ignoriert | ja |
| 16 | Absenderdomain ohne DMARC-Policy (dmarc=none) | A | triage (dmarc_unverified) | **nein** | A | ja |
| 17 | MX schreibt keinen Authentication-Results-Header | A | triage (dmarc_unverified) | **nein** | A | ja |
| 18 | DMARC fail (gefälschter Absender) | triage | quarantined | ja | triage | ja |
| 19 | Postfach setzt Delivered-To auf sich, Fall-Adresse in X-Original-To | A | abgewiesen und gelöscht | **nein** | A | ja |
| 20 | Weitergeleitet an Catch-all (neue Message-ID) | A | triage (catch_all) | **nein** | triage | **nein** |
| 21 | Neue Mail an Catch-all, Kontakt mit genau einem Fall | D | triage (catch_all) | **nein** | D | ja |
| 22 | Neue Mail an Catch-all, Kontakt mit zwei Fällen | triage | triage | ja | triage | ja |
| 23 | Antwort auf Angebots-/Automationsmail, Reply-To = Catch-all | D | triage (catch_all) | **nein** | D | ja |
| 24 | Antwort auf Angebotsmail, Reply-To = eigenes Studiopostfach | D | kommt nie an | **nein** | kommt nie an | **nein** |
| 25 | Alte Mail nach Secret-Rotation beantwortet | D | abgewiesen | **nein** | abgewiesen | **nein** |
| 26 | Antwort in Thread ohne Fall | triage | Thread ohne Fall | ja | triage | ja |

**Heute: 13/26 (50 %). Prototyp: 23/26 (88 %).**

Fehlfälle heute, nach Ursache:

1. **Bug, sofort fixbar:** `InboundMimeMessage` ruft `PlainTextBody::fromHtml` ohne Import
   (`app/Engagement/Support/InboundMimeMessage.php:5,76`; die Klasse liegt in
   `app/Documents/Support/PlainTextBody.php:18`). Jede Mail ohne Textteil wirft, der Poller
   meldet den Fehler, setzt `Seen` und die Mail ist für Auri verloren
   (`PollInboundMailbox.php:101-108`). Viele Mobil- und Webmailer senden nur HTML. (03)
2. **Nur Thread-Teilnehmer gelten als Absender.** Partner, Plus-Adresse: Triage. (10, 11)
3. **Auto-Replies werden als Kundenantwort zugeordnet** und würden den Antwort-Stopp auslösen. (13, 14)
4. **`dmarc=none` oder fehlender Header heißt Triage**, auch wenn das HMAC-Token stimmt. Viele
   Privat- und Vereinsdomains haben keine DMARC-Policy. (16, 17)
5. **Nur der erste Empfänger-Header zählt.** Schreibt das Catch-all-Postfach `Delivered-To`
   auf sich selbst, wird jede Antwort abgewiesen und gelöscht. Ob das in Produktion passiert,
   hängt vom MTA ab und ist ungeprüft. (19)
6. **Catch-all ordnet nie zu**, auch bei eindeutigem Absender. (21, 23)
7. **Kundenmails außerhalb der Konversation tragen kein Token** und keine gespeicherte
   Message-ID. (23, 24)

Bleiben auch mit Prototyp offen: Weiterleitung durch die Kundin mit zwei offenen Fällen (20),
Antworten an die eigene Studioadresse (24, nur durch Ausgangsänderung lösbar), Adressen nach
Rotation (25, gewollt so).

Nicht gemessen: Zuordnung nach Inhalt (Kundin antwortet in Fall A, meint aber Fall B). Kein
Header-Verfahren löst das.

## 5. Team-Rollen und Gutscheine

- Rollen: `StaffRole` mit `admin`, `manager`, `contributor`, `reader`
  (`app/Enums/StaffRole.php:15-29`). Inhaber = die eine Admin-Person; Übergabe tauscht Admin
  und Manager (`app/Staff/Http/Controllers/OwnershipController.php:24-36`). Ein separates
  „Inhaber“-Feld gibt es nicht. Crew ist eine Zuordnung pro Shooting, keine Rolle
  (`app/Crm/Models/CrewAssignment.php`). Empfängergruppen der Automationen: Kunde, Crew, Studio
  (`app/Automation/Enums/AutomationRecipient.php:19-21`).
- Gutscheine: gibt es nicht, auch kein Ablaufdatum. Nur Rabattfelder auf Angebot und
  Positionen (siehe Tabelle in 3).

## 6. Empfehlung

### Grundsatz

Die Engine wächst aus E-08 heraus. `AutomationRun` mit Idempotenz-Key, Entwürfe mit Status
`awaiting_approval` und die Freigabe im Posteingang (`FireAutomationRule.php:142-151`) sind
genau die Leitplanken aus dem Epic („Standardmodus Entwurf“, „jeder Schritt im Verlauf“).
Zusätzliche Infrastruktur (BullMQ, pg-boss, n8n) ist nicht nötig: Postgres, Redis/Horizon und
der Scheduler-Container reichen.

### Scheduler: Warte-Tabelle statt verzögerter Jobs · **M**

- Jeder Warte-Baustein schreibt eine Zeile `workflow_waits` (`tenant_id`, Run, Schritt,
  `due_at`, `state`, `claimed_at`). Sichtbar, abfragbar, abbrechbar per Query.
- Ein Minutenlauf im bestehenden Scheduler (wie `mail:poll-inbound`) holt fällige Zeilen mit
  `due_at <= now()` per `FOR UPDATE SKIP LOCKED`, setzt `claimed_at` und dispatcht den Schritt.
  `<= now()` statt exaktem Tag holt ausgefallene Läufe nach.
- Exactly-once pro Schritt wie heute: Unique-Key (Run, Schritt, Iteration) in der Lauf-Tabelle,
  Claim vor der Wirkung. Versand bleibt at-least-once; der Claim verhindert den zweiten
  Entwurf, nicht den zweiten SMTP-Versuch.
- Geplante Nachrichten (E-13) auf dieselbe Tabelle oder denselben Nachlauf umstellen, dann
  verschwindet die reine Redis-Abhängigkeit aus Abschnitt 1.

### Event-Outbox · **M**

- Tabelle `domain_events` (`tenant_id`, Typ, Fall, Payload, `occurred_at`, `dispatched_at`),
  geschrieben in derselben Transaktion wie die Zustandsänderung. Ein Relay im Scheduler
  (oder `afterCommit`) reicht sie an die Engine; Konsument dedupliziert über die Event-ID.
- Bestehende Events (`LeadCaptured`, `CaseBooked`, `ContractSigned`, `InstallmentPaid`,
  `InstallmentOverdue`, `ShootStatusChanged`, `ShootCancelled`, `LeadStageChanged`) zusätzlich
  in die Outbox schreiben. Neu: `QuoteSent`, `QuoteAccepted`, `QuestionnaireShared`,
  `QuestionnaireSubmitted` (braucht einen Abgabezustand), `ShootRescheduled`,
  `GalleryPublished`, `ClientMessageReceived`, `AlbumOrdered` (nach fachlicher Klärung).
- Teilaufwand: Tabelle und Relay **S**, die acht neuen Events an ihren Actions **M**.
- Jahrestag: Datumsregel mit jährlicher Wiederholung, **S**. Gutschein als eigenes Modell
  mit Ablaufdatum: **M**, gehört nicht in den Kern.

### Antwort-Stopp-Zuordnung · **M** (drei Teile)

1. **Bugfix HTML-Mails · S.** Fehlender Import in `InboundMimeMessage`. Eigenes Fix-Ticket,
   unabhängig von der Engine, sollte sofort kommen.
2. **Ausgang · M.** Jede Kundenmail (Angebot, Rechnung, Galerie, Fragebogen, Automation,
   Workflow-Schritte) bekommt die Fall-/Thread-Reply-To und eine gespeicherte Message-ID.
   Dafür braucht jeder Fall einen Thread (heute erst beim ersten Kontakt angelegt).
3. **Eingang · M.** Reihenfolge wie im Prototyp (`spikes/auric-139/ReplyMatchingSpikeTest.php`,
   Funktion `spikeProposedMatch`):
   1. Empfänger aus allen Headern (`Delivered-To`, `X-Original-To`, `To`, `Cc`) prüfen; nur
      Studio-Adressen werden angenommen, wie heute.
   2. Auto-Replies und Bounces aussortieren (`Auto-Submitted ≠ no`, `Precedence`,
      `X-Autoreply`, `mailer-daemon`, `multipart/report`): speichern, aber nicht als
      Kundenantwort werten.
   3. `dmarc=fail` → Quarantäne wie heute.
   4. Gültiges Token → Thread. Absender muss Kontakt *am Fall* sein (nicht nur
      Thread-Teilnehmer), `+tag` normalisiert. Hier reicht `dmarc=none`, weil das Token den
      Besitz belegt.
   5. `In-Reply-To`/`References` gegen gespeicherte Message-IDs, gleiche Absenderregel.
   6. Nur mit `dmarc=pass`: Absender ist Kontakt mit genau einem offenen Fall → dieser Fall.
   7. Sonst Triage.

Antwort-Stopp selbst · **S**, sobald die Zuordnung steht: Er greift bei jeder zugeordneten
Kundenantwort und jeder Portalnachricht. Nach der Leitplanke „im Zweifel stoppen“ stoppt eine
Triage-Mail, deren Absender Kontakt an einem Fall ist, auch die Workflows aller Fälle dieses
Kontakts, bis jemand sie zuordnet.

### Gesamt

Kern (Warte-Tabelle, Outbox mit neuen Events, Zuordnung, Antwort-Stopp): **L**, aus vier
M-Teilen und zwei S-Teilen. Der HTML-Bugfix ist unabhängig davon und klein.

### Offene Punkte

- Delivered-To-Verhalten des Produktions-Postfachs prüfen (Fall 19). Trifft es zu, kommen
  heute gar keine Antworten über IMAP an.
- Welche Reply-To die Studios in den Einstellungen gesetzt haben (Fall 24).
- Mandantenfähigkeit: alles ist heute eine Instanz pro Studio. Neue Tabellen bekommen
  `tenant_id` wie alle anderen, die Läufe bleiben pro Instanz.

## Messung wiederholen

```
mkdir -p apps/studio/tests/Feature/SpikeAuric139
cp spikes/auric-139/ReplyMatchingSpikeTest.php apps/studio/tests/Feature/SpikeAuric139/
docker compose run --rm -e APP_SURFACE=admin -e APP_KEY=base64:<32 Byte> php \
  php artisan test tests/Feature/SpikeAuric139
rm -r apps/studio/tests/Feature/SpikeAuric139
```
