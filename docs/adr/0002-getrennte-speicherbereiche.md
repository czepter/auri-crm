# ADR-0002: Dokumente und Galerie-Medien in getrennten Speicherbereichen

Status: angenommen, 2026-12-24 (AURIC-324)

## Kontext

Alle Objekte liegen heute in einem Bucket hinter der Disk `s3`
(`apps/studio/config/filesystems.php`), in Coolify auf dem Dienst `rustfs` mit
dem Volume `rustfsdata`. Rechnungen von wenigen Kilobyte teilen sich das Volume
mit Galerie-Originalen von mehreren Gigabyte. Ein Backup nur der Dokumente,
ein Limit nur für Galerien oder ein Umzug nur eines Teils geht so nicht.

Die Bestandsaufnahme (Anhang) hat 54 Dateien unter `apps/studio/app`, drei
Seeder, 91 Testdateien, die CI und vier Compose- bzw. Skriptdateien gefunden,
die den Speicher berühren. Daraus folgen vier Befunde, die die Entscheidung
prägen:

1. **Fehlende Dokumente werden still neu erzeugt.** `RenderInvoiceJob`,
   `RenderCreditNoteJob`, `StoredPdf::response()`/`contents()`,
   `MergeDataSnapshot::remember()` und `EnsureContractArtifact` prüfen per
   `exists()` und rendern bzw. frieren neu ein, wenn die Datei fehlt. Sieht die
   App nach dem Umschalten einen leeren Dokumentbereich, entstehen
   ausgestellte Rechnungen mit heutigen Daten neu, und ein Vertrags-PDF
   bekommt andere Bytes als der Hash in `contract_signatures`. Ein Lesen ohne
   Rückfall auf den alten Bestand ist deshalb keine Option.
2. **Signierte Links gibt es nur auf Medien-Bereich-Objekte**, wenn die
   Studio-Exporte dort liegen: `GalleryAssetController::original()` und
   `StudioExportController::download()` leiten auf `temporaryUrl()` um. Jeder
   Dokumentabruf läuft durch PHP (`response()`, `download()`, `get()`).
3. **Der rohe `S3Client` ist an `s3` gebunden** (`AppServiceProvider`) und
   trägt Mehrteil-Upload, ZIP-Bau, Range-Download und das Schreiben der
   Studio-Exporte (`PackStudioExport` → `BuildGalleryZip::stream()` →
   `MultipartUploadGateway`).
4. **Löschlücken, behoben mit AURIC-337.** `variants/…` (der
   Bildgrößen-Cache aus `ImageVariant::deliver()`) entfernte weder
   `DeleteGallery` noch `EraseContactDsgvo` noch `DeleteTenant`.
   `exports/galleries/<galerie>.json` und `quarantine/<upload>/…` tragen keine
   Studio-ID im Pfad und überlebten `DeleteTenant`. Heute löscht
   `PurgeGalleryObjects` die Varianten mit und ohne Wasserzeichen, zweimal:
   sofort und zehn Minuten später, nach jedem Abruf, der die Galerie vor dem
   Löschen geladen hat. `DeleteTenant` findet die Dateien ohne Studio-ID über
   `multipart_uploads` und die Audit-Zeilen `gallery.deleted`.
   `EraseContactDsgvo` löscht die Favoriten- und Kommentardateien gelöschter
   Galerien eines Projekts nur dieser Person und nimmt die Person aus allen
   anderen Dateien des Studios (`ScrubGalleryExports`). Neue Dateien tragen
   je Eintrag die Kontakt-ID; ältere nur den Namen, und ein Name, den mehrere
   Kontakte tragen, bleibt stehen. Altbestand listet `storage:orphans`.

## Entscheidung

### Dienste und Disks

- Der bestehende Dienst `rustfs` mit `rustfsdata`, Bucket `AWS_BUCKET` und
  den Magic Envs `SERVICE_URL_RUSTFS`, `SERVICE_PASSWORD_RUSTFSKEY`,
  `SERVICE_PASSWORD_RUSTFSSECRET` wird der Medienbereich. Kein Wert ändert
  sich, kein Objekt zieht um.
- Neu: Dienst `rustfs-documents`, Volume `rustfsdocuments`, Init-Dienst
  `rustfs-documents-init`, Zugangsdaten aus `SERVICE_PASSWORD_RUSTFSDOCSKEY`
  und `SERVICE_PASSWORD_RUSTFSDOCSSECRET`, Bucket `${DOCUMENTS_BUCKET:-documents}`.
  Kein `SERVICE_URL_*`, also keine Domain, nur im internen Netz erreichbar.
  Gilt für `docker-compose.yml`, `docker-compose.coolify.yml` und
  `docker-compose.coolify.preview.yml`; die CI bekommt einen zweiten
  RustFS-Service-Container und legt beide Buckets an.
- Disks `media` (liest weiter `AWS_*`) und `documents` (liest
  `DOCUMENTS_ENDPOINT`, `DOCUMENTS_BUCKET`, `DOCUMENTS_ACCESS_KEY_ID`,
  `DOCUMENTS_SECRET_ACCESS_KEY`; Region und Pfadstil von `AWS_*`). `s3`
  entfällt. `FILESYSTEM_DISK=s3` im `docker/app/Dockerfile` wird `media`;
  kein App-Code nutzt die Default-Disk, das ändert nur das Verhalten von
  Paketen, die es tun würden.
- Der `S3Client`-Singleton bindet an `media`.

### Zuordnung nach Schlüsselpräfix

| Präfix | Bereich |
|---|---|
| `galleries/` (Originale, Ableitungen, `zips/`, Demo-, E2E- und Marketing-Bilder) | media |
| `variants/` (Bildgrößen-Cache) | media |
| `quarantine/` (laufende Uploads) | media |
| `exports/<studio>/<export>.zip` (Studio-Export, beide Arten) | media, siehe unten |
| `invoices/` inkl. `<pdf>.json` (`MergeDataSnapshot`) | documents |
| `credit-notes/` inkl. `<pdf>.json` | documents |
| `contracts/` | documents |
| `legacy-documents/` (importierte Originale von Rechnung, Gutschrift, Angebot, Altdokument) | documents |
| `form-instance-files/` (Fragebogen-Dateien) | documents |
| `branding/` (Logo, Kontaktbild) | documents |
| `catalog/` (Bilder an Paket- und Angebotszeilen) | documents |
| `showcase/` (Bilder an Paketen und Angeboten) | documents |
| `exports/galleries/<galerie>.json` (Favoriten und Kommentare gelöschter Galerien) | documents |

Abweichung vom Vorschlag im Ticket: **Studio-Exporte bleiben im Medienbereich.**
Sie sind abgeleitete Kopien, laufen nach `StudioExport::VALID_DAYS` ab
(`prunable`), können als Galerie-Export Gigabyte groß sein, werden über den an
`media` gebundenen Mehrteil-Upload geschrieben und per signiertem Link
ausgeliefert. Im Dokumentbereich bräuchten sie eine Domain, einen zweiten
`S3Client` und belegten das Backup mit Kopien, die es nicht braucht.

### Übergang: Lesen mit Rückfall, Schreiben nur neu, Löschen in beiden

Solange die Dokumentkopien nicht vollständig übernommen sind, ist `documents`
eine Disk mit eigenem Flysystem-Adapter über zwei Ziele: dem neuen
Dokumentbucket und `media` (das ist der alte Bucket, dieselben Zugangsdaten
wie bisher `s3`). Kein zusätzliches Paket, Laravel registriert ihn per
`Storage::extend()`.

| Operation | Verhalten |
|---|---|
| `fileExists`, `read`, `readStream`, `mimeType`, `fileSize`, `lastModified` | erst neu, bei Fehlen alt |
| `write`, `writeStream` | nur neu |
| `copy`, `move` | Quelle mit Rückfall lesen, nur neu schreiben (kein serverseitiges Kopieren über Buckets) |
| `delete`, `deleteDirectory` | in beiden |
| `listContents`, `directories` | Vereinigung beider |
| `temporaryUrl` | nicht unterstützt; kein Dokumentpfad braucht ihn |

Für und Wider:

- Für: `RenderInvoiceJob`, `StoredPdf`, `MergeDataSnapshot::remember()`,
  `Contract::hasArtifact()` und `InvoiceController::previewSheet()` sehen den
  alten Bestand und erzeugen nichts neu. Das Kundenportal (Rechnungsseite aus
  dem Snapshot seit #992, Vertrag, Fragebogen, Logo) und Mailanhänge
  (`AttachesInvoicePdf`, `CreditNoteSent`) funktionieren ab der ersten
  Sekunde nach dem Deploy. Der Umzug darf beliebig lange dauern und
  abbrechen.
- Für: Eine DSGVO-Löschung (`EraseContactDsgvo`, `FormInstanceFile::purge()`,
  `DeleteImported*`, `DeleteLegacyDocument`) und `DeleteTenant` entfernen
  ohne eigene Logik auch die alte Kopie.
- Wider: Ein Fehlgriff kostet einen zweiten HEAD-Request. Betrifft nur
  Dateien, die wirklich fehlen oder noch nicht kopiert sind.
- Wider: `MergeDataSnapshot::remember()` liest einen alten Snapshot, schreibt
  ihn aber nicht in den neuen Bereich. Das ist richtig so, der Umzugsbefehl
  kopiert ihn; ein Schreiben beim Lesen würde mit dem Befehl um denselben
  Schlüssel konkurrieren.
- Wider: Der Rückfall verdeckt eine unvollständige Übernahme. Deshalb prüft
  der Umzugsbefehl gegen die Datenbank (unten) und nicht nur gegen den
  Bucket-Inhalt.

#### Wann ein Objekt als fehlend gilt

Rückfall nur, wenn der neue Bucket sagt, dass das Objekt fehlt. Jeder andere
Fehler wirft. Sonst meldet `exists()` bei einem Ausfall des Dokumentdienstes
`false`, und die Wachen aus Befund 1 erzeugen Rechnungen, Snapshots und
Vertrags-PDFs neu.

Heute: Laravels `exists()` ruft Flysystems `has()`, also `fileExists()` und
danach `directoryExists()`. `fileExists()` des S3-Adapters ist
`doesObjectExistV2()`: 404 heißt `false`, jeder andere Fehler wirft. Laravels
`get()`, `readStream()` und `delete()` fangen dagegen bei `'throw' => false`
jeden `UnableToReadFile`/`UnableToDeleteFile` ab, egal ob die Ursache ein
fehlendes Objekt oder ein Netzwerkfehler ist. Die Wachen aus Befund 1 hängen
alle an `exists()`, das ist die Stelle, auf die es ankommt.

| Antwort des neuen Buckets | Adapter |
|---|---|
| 2xx | Objekt da, kein Rückfall |
| 404 (`NoSuchKey`, `NotFound`) | fehlt, Rückfall auf alt |
| 403 auf `HeadObject` | Gegenprobe `HeadBucket` mit denselben Zugangsdaten: gelingt sie, fehlt das Objekt (AURIC-77), Rückfall; schlägt sie fehl, wirft der Adapter |
| 403 mit Fehlercode `InvalidAccessKeyId`, `SignatureDoesNotMatch`, `AccessDenied` auf `HeadBucket` | wirft |
| 5xx, Timeout, Verbindungsfehler | wirft, nie Rückfall |

Den Fehlercode allein kann der Adapter nicht nutzen: Eine Antwort auf
`HEAD` hat keinen Rumpf, das SDK sieht bei 403 nur `Forbidden`, ob das Objekt
fehlt oder die Zugangsdaten falsch sind. Die Gegenprobe `HeadBucket`
unterscheidet beides, weil falsche Zugangsdaten auch dort 403 liefern, ein
fehlendes Objekt nicht. Sie kostet einen Request nur im seltenen 403-Fall.
Dieselbe Regel gilt für den alten Bucket: Dort fehlend heißt `false` bzw.
`UnableToReadFile`, jeder andere Fehler wirft.

Tests in PR 2: 404 fällt zurück; 403 mit gelingender Gegenprobe fällt
zurück; 403 mit 403 auf `HeadBucket` (falsche Zugangsdaten) wirft; 500 und
Verbindungsfehler werfen, und `RenderInvoiceJob` rendert dabei nicht neu.
Gegen `Aws\MockHandler`, wie `mockS3Client()` in `tests/Pest.php`, plus ein
Lauf gegen echtes RustFS in der CI für 404 und Rückfall.

#### Löschen in beiden Buckets

Der Adapter löscht in beiden Buckets und wirft, sobald eine Seite fehlschlägt,
nachdem er die andere versucht hat. S3-`DeleteObject` auf ein fehlendes
Objekt gelingt, also ist jede Wiederholung harmlos.

Reihenfolge: erst der Medienbucket, dann der Dokumentbucket. Andersherum
bliebe ein Rennen mit `storage:move-documents` offen: Die App löscht im
Dokumentbucket (dort liegt noch nichts), der Befehl schreibt seine Kopie und
sieht die Quelle noch, dann löscht die App im Medienbucket. Die Kopie
überlebte, und der Vergleich meldete sie nicht, weil er nur Quellschlüssel
zählt. Mit dem Medienbucket zuerst gilt für jede Verschränkung:

- Endet das Schreiben des Befehls vor dem Löschen im Medienbucket, entfernt
  das anschließende Löschen im Dokumentbucket die Kopie.
- Endet es danach, sieht Schritt 3 des Befehls die Quelle nicht mehr und
  entfernt die Kopie selbst.
- Liest der Befehl erst nach dem Löschen im Medienbucket, findet er nichts
  zu kopieren.
- Scheitert das Löschen im Medienbucket, versucht der Adapter trotzdem den
  Dokumentbucket und wirft. Bis zur Wiederholung kann der Befehl die noch
  vorhandene Quelle erneut kopieren; die Wiederholung löscht wieder erst
  im Medienbucket, dann die Kopie. Bleibt der Job endgültig liegen, liegen
  beide Kopien noch, und der gescheiterte Job ist sichtbar.

Damit der Fehler ankommt, wirft der Adapter keinen `UnableToDeleteFile`,
den Laravel bei `'throw' => false` verschluckt, sondern eine eigene Ausnahme.
`'throw' => true` für die ganze Disk ginge nicht: Dann wirft auch `get()` bei
einem fehlenden Objekt, und `StoredPdf::read()` würde nicht mehr `null`
liefern und neu rendern.

Wiederholbar ist eine Löschung nur, solange noch jemand die Pfade kennt:

- `DeleteTenant` löscht Dateien vor den Zeilen; ein Abbruch lässt die Zeilen
  stehen, der nächste Lauf von `studio:delete-due` setzt fort.
- `FormInstanceFile::purge()` löscht Datei vor Zeile, ebenso.
- `EraseContactDsgvo`, `DeleteImportedInvoice`, `DeleteImportedCreditNote`,
  `DeleteImportedQuote`, `DeleteLegacyDocument` und `AttachOriginalFile`
  löschen per `DB::afterCommit()`, wenn die Zeilen schon weg sind. Hier
  ersetzt PR 2 den direkten Aufruf durch einen Job `PurgeDocumentObjects`
  mit den Pfaden, nach dem Muster von `PurgeGalleryObjects`, mit
  Wiederholungen durch Horizon. Ein endgültig gescheiterter Job landet bei
  den fehlgeschlagenen Jobs und lässt sich mit `queue:retry` neu starten.

Heute verschluckt `'throw' => false` einen gescheiterten Löschaufruf in all
diesen Stellen still. Die neue Regel gilt für die Disk `documents`; die
Medienseite bleibt, wie sie ist.

Der Rückfall bleibt, bis die alten Dokumentkopien in einem eigenen,
ausdrücklich freigegebenen Schritt aus dem Medienbucket entfernt sind. Ohne
ihn träfe eine DSGVO-Löschung nur noch die neue Kopie.

### Umzug: `php artisan storage:move-documents`

Ein Befehl in `app/Media/Console/Commands`, mehrfach ausführbar, löscht nie.

1. Listet im Medienbucket alle Schlüssel unter den Dokumentpräfixen. Ein
   Schlüssel unter keinem bekannten Präfix wird gemeldet, nicht kopiert.
2. Kopiert jeden Schlüssel, der im Dokumentbucket fehlt, per Stream. Ein
   vorhandenes Ziel wird nie überschrieben: Es ist entweder schon kopiert oder
   nach dem Deploy neu geschrieben worden und damit aktueller.
3. Prüft nach jeder Kopie, ob die Quelle noch existiert. Fehlt sie, wurde sie
   während der Kopie gelöscht (DSGVO, Galerie, Studio), und die frische
   Kopie wird wieder entfernt.
4. Gibt je Präfix Anzahl und Gesamtgröße in Quelle und Ziel aus und
   vergleicht für jeden Quellschlüssel die SHA-256 der Bytes im Ziel
   (gestreamt; ETags sind über Anbieter und Mehrteil-Uploads nicht
   vergleichbar). Die Summen entscheiden nicht über den Exit-Code: Nach dem
   Deploy liegen neue Dokumente nur im Ziel, gleiche Zahlen gäbe es nie.
   Fehlt ein Quellschlüssel im Ziel oder weicht er ab, wird er mit
   `lastModified` beider Seiten gelistet. Ist das Ziel neuer, wurde es nach
   dem Deploy an gleicher Stelle neu geschrieben (`branding/<studio>/logo.*`,
   `kontakt.webp`); das wird gemeldet, lässt den Lauf aber nicht scheitern.
   Ein älteres oder gleich altes Ziel ist ein verlorenes Rennen und lässt ihn
   scheitern.
5. Prüft jede Pfadspalte der Datenbank gegen den Dokumentbucket ohne
   Rückfall: `invoices.pdf_path` (und `.json`, sofern im Quellbucket
   vorhanden), `credit_notes.pdf_path`, `file_path` an Rechnung, Gutschrift,
   Angebot und Altdokument, `contracts.artifact_path`,
   `form_instance_files.path`, `studio_settings.logo_path` und
   `portal_contact_avatar_path`, `package_items.image_path`,
   `quote_items.image_path`, `showcase_paths` an Paket und Angebot,
   `packages.portal_image_path`. Fehlende werden gelistet.
6. Exit-Code ungleich 0, solange Schritt 4 einen fehlenden oder nicht neueren
   Schlüssel oder Schritt 5 eine fehlende Datei meldet.

Optionen: `--dry-run` (nur zählen und vergleichen), `--reverse` (Rückweg,
unten). Bricht der Befehl ab, setzt ein neuer Lauf dort fort, weil Schritt 2
Vorhandenes überspringt.

Der Befehl verweigert den Lauf, wenn `documents` und `media` auf denselben
Endpunkt und Bucket zeigen.

### Dateien, die während des Umzugs entstehen, sich ändern oder verschwinden

- **Neu:** nur im Dokumentbucket, der Befehl sieht sie nicht als Quelle.
- **Geändert:** Dokumente sind bis auf Logo und Kontaktbild write-once
  (Rechnungs- und Gutschrift-PDFs und Snapshots hinter `exists()`-Wache,
  Altdokumente mit Hash im Namen, Fragebogen-Dateien mit Cuid, Bilder mit
  Zufallsnamen). Logo und Kontaktbild landen neu im Dokumentbucket; Schritt 2
  überschreibt sie nicht. Restrisiko: Schreibt jemand das Logo genau zwischen
  Prüfung und Kopie, gewinnt die ältere Kopie. Schritt 4 listet das; das
  Logo wird dann neu hochgeladen.
- **Gelöscht:** löscht über den Adapter in beiden Buckets; Schritt 3 fängt
  das Rennen mit einer laufenden Kopie.

### Zeitraum zwischen Deploy und abgeschlossenem Umzug

Deploy mit den neuen Diensten aktiviert Bucket und Rückfall gleichzeitig.
Danach `storage:move-documents` einmal, dann so lange erneut, bis er mit 0
endet. Wartungsmodus ist nicht nötig. Wer ausführt, entscheidet der
Betreiber; der Befehl läuft nicht automatisch im `migrate`-Dienst, weil ein
fehlgeschlagener Vergleich sonst jeden Deploy blockiert.

### Rückweg

Der alte Bestand bleibt im Medienbucket vollständig liegen. Nach dem
Umschalten entstandene oder geänderte Dokumente gibt es nur im
Dokumentbucket. Ein reines Zurücksetzen von `VERSION` ließe die alte Version
sie nicht finden, und sie würde Rechnungs-PDFs und Snapshots neu erzeugen
(Befund 1).

1. `php artisan down` auf der neuen Version, damit nichts mehr geschrieben
   wird, und zwar in jedem App-Container (`admin`, `portal`, `api`, `horizon`,
   `scheduler`): Der Wartungsmodus liegt als Datei im Container, und die
   Container teilen keinen Speicher.
2. `php artisan storage:move-documents --reverse`: kopiert vom Dokument- in
   den Medienbucket alle Schlüssel, die dort fehlen oder andere Bytes haben.
   Hier ist der Dokumentbucket maßgeblich, also wird überschrieben. Löschungen
   nach dem Umschalten haben beide Kopien getroffen und kommen nicht zurück.
   Vergleich wie Schritt 4, Exit 0 erst ohne Abweichung.
3. `VERSION` auf den vorigen Stand, neu deployen. Der Dienst
   `rustfs-documents` darf mit Volume weiterlaufen. Eine Version ohne den
   Rückfall-Adapter (PR 2) liest die `DOCUMENTS_*`-Variablen nicht. Eine
   Version mit PR 2 liest sie aus der unveränderten Compose-Datei und bleibt
   getrennt; für sie ist dieser Rückweg nicht nötig.

#### Erneut umschalten nach einem Rückweg

Solange die alte Version läuft, treffen DSGVO-Löschungen, Studio-Löschungen
und Logo-Änderungen nur den Medienbucket. Der Dokumentbucket hält danach
gelöschte und veraltete Dateien. Beim nächsten Umschalten sähe die App sie
zuerst, eine gelöschte Rechnung wäre wieder abrufbar, und der Umzugsbefehl
überschriebe veraltete Ziele nicht.

Deshalb startet der Dokumentbucket vor dem erneuten Umschalten leer:

1. Voraussetzung: `--reverse` hat vor dem Rückweg mit 0 geendet. Dann liegt
   jedes Dokument des Dokumentbuckets auch im Medienbucket.
2. Leeren des Dokumentbuckets als eigener Schritt mit ausdrücklicher
   Freigabe, auf der alten Version, mit dem `aws`-CLI-Image aus
   `rustfs-documents-init` (`aws s3 rm s3://documents --recursive`). Kein
   Artisan-Befehl: Die alte Version kennt den Dokumentbucket nicht, und
   die neue soll keinen Befehl tragen, der Dokumente löscht.
3. Danach erneut deployen und `storage:move-documents` wie beim ersten Mal.

Ein vergessenes Leeren erkennt der Befehl nicht sicher: Schlüssel, die nur
im Dokumentbucket liegen, sind nach einem Deploy der Normalfall. Schritt 2
ist deshalb fester Teil des Rückwegs und nicht des Befehls.

### Installationen ohne die neuen Variablen

Fehlt `DOCUMENTS_BUCKET`, ist `documents` eine zweite Disk auf dem
Medienbucket mit dessen Zugangsdaten, ohne Rückfall-Adapter. Verhalten wie
heute, nichts zieht um, der Umzugsbefehl verweigert sich. Betrifft lokale
`.env`-Dateien, die CI-Unit-Tests und jeden Stand nach dem ersten PR, bevor
die Compose-Dateien den neuen Dienst tragen. In Coolify kommen die Variablen
mit der Compose-Datei, und Coolify erzeugt die neuen Magic Envs beim ersten
Deploy; dort tritt der Fall nicht ein.

Ist `DOCUMENTS_BUCKET` gesetzt, aber `DOCUMENTS_ENDPOINT`,
`DOCUMENTS_ACCESS_KEY_ID` oder `DOCUMENTS_SECRET_ACCESS_KEY` leer, bricht die
App beim Booten mit einer Meldung ab, die die fehlende Variable nennt. Kein
stiller Rückfall auf den Medienbucket. Ob die Zugangsdaten stimmen, prüft
der Boot nicht; das fällt beim ersten Zugriff als Fehler auf (Tabelle oben).

### Domain für Dokumente

Keine. Jeder Dokumentabruf läuft durch die App, und mit den Studio-Exporten im
Medienbereich erzeugt kein Code einen signierten Link auf ein Dokument.
`DOCUMENTS_ENDPOINT` zeigt in allen Diensten auf `http://rustfs-documents:9000`.

### Löschen in beiden Bereichen

| Aktion | documents | media |
|---|---|---|
| `DeleteGallery` | schreibt `exports/galleries/<galerie>.json` | `PurgeGalleryObjects` löscht Präfix, verstreute Schlüssel und `variants/` |
| `EraseContactDsgvo` | Altdokumente der Art „Sonstiges“ (Verträge bleiben), Angebots-Originale, Fragebogen-Dateien, `exports/galleries/` (ganz oder ohne die Person) | über `PurgeGalleryObjects`: Assets, Ableitungen, Uploads, ZIP-Teile, `variants/` |
| `DeleteTenant` | `<präfix>/<studio>`, Fragebogen-Verzeichnisse, `exports/galleries/` | `<präfix>/<studio>`, `quarantine/`, `variants/` |
| `StudioExport::pruning()` | – | Export-ZIP |

Die Löschlücken aus Befund 4 bestanden unabhängig von dieser Trennung und
sind mit AURIC-337 geschlossen, siehe dort.

### Studio-Export

`PackStudioExport` liest Rechnungen, Gutschriften und Originale über
`documents` (mit Rückfall vollständig, auch mitten im Umzug), Galeriebilder
über `media`, und schreibt das ZIP nach `media`. Inhalt unverändert.

### Aufteilung in PRs

Jeder PR ist für sich lauffähig und ändert das Produktionsverhalten erst mit
PR 3.

1. **Disks und Aufrufer.** `media` und `documents` in `filesystems.php`,
   `documents` ohne eigene Variablen auf dem Medienbucket. Alle `'s3'` im
   App-Code, in Seedern und Tests auf den richtigen Bereich; `S3Client` an
   `media`; `FILESYSTEM_DISK=media`; `DeleteTenant` auf beiden. Ein Test je
   Domäne mit zwei gefälschten Disks belegt, dass neue Dateien im richtigen
   Bereich landen. In Produktion keine Änderung, beide Disks zeigen auf
   denselben Bucket. Größter, aber mechanischer PR; bei Bedarf zu teilen in
   Medien- und Dokumentseite.
2. **Rückfall-Adapter und Umzugsbefehl.** Adapter mit der Fehlerregel und
   dem Löschen in beiden Buckets, `PurgeDocumentObjects`, Abbruch bei
   unvollständigen `DOCUMENTS_*`, `Storage::extend()`,
   `storage:move-documents` mit `--dry-run` und `--reverse`, Tests für alles,
   davon einer gegen echtes RustFS. Inaktiv, solange `DOCUMENTS_BUCKET` fehlt.
3. **Compose, CI, Doku.** Dienst, Volume und Init in allen drei
   Compose-Dateien, `DOCUMENTS_*` an jedem App-Dienst, zweiter RustFS in der
   E2E-Job-Definition, `.env.example`, `README.md`, `docs/deployment.md`,
   `apps/studio/docs/media.md`. Dieser Deploy aktiviert die Trennung.
4. **Später, eigenes Ticket, eigene Freigabe:** alte Dokumentkopien aus dem
   Medienbucket entfernen, danach den Rückfall-Adapter.

Keine Datenbank-Migration und keine neue Dependency: Pfade bleiben gleich,
nur der Bucket ändert sich, und Flysystem bringt alles für den Adapter mit.

## Verworfene Alternativen

- **Zwei Buckets in einem RustFS-Dienst.** Gleiches Volume, nicht getrennt
  sicherbar (im Ticket entschieden).
- **Erst kopieren, dann umschalten, ohne Rückfall.** Zwischen der letzten
  Kopie und dem Umschalten entstehen Dokumente nur im alten Bucket; nach dem
  Umschalten fehlen sie, und Befund 1 erzeugt sie neu. Ginge nur mit
  Wartungsfenster über Kopie und Deploy, und ein Rückweg wäre wieder ein
  Wartungsfenster.
- **Wartungsmodus über die ganze Umstellung.** Dokumente sind klein, die
  Kopie wäre kurz. Verworfen, weil der Rückfall dasselbe ohne Ausfall leistet
  und für die DSGVO-Löschung ohnehin gebraucht wird.
- **Kopieren beim Lesen.** Jeder Fehlgriff kopiert die Datei in den neuen
  Bucket. Macht GET-Anfragen zu Schreibern, konkurriert mit dem Befehl und
  ersetzt ihn nicht, weil nie gelesene Dateien nie umziehen.
- **Dokumente nach DB-Spalten statt nach Präfix umziehen.** Verpasst
  Snapshots (`<pdf>.json` hat keine Spalte) und verwaiste Dateien, die eine
  DSGVO-Auskunft trotzdem betreffen. Die DB dient als Gegenprobe (Schritt 5).
- **Studio-Exporte im Dokumentbereich.** Siehe Abweichung oben.
- **Eigene Domain für `rustfs-documents`.** Zweite öffentliche Tür ohne
  einen Aufrufer, der sie braucht.

## Konsequenzen

- Zwei Volumes, getrennt sicherbar und begrenzbar; Backups selbst sind nicht
  Teil dieses Tickets.
- Ein zusätzlicher Container (RustFS) und ein Init-Container pro Stack,
  auch in jeder Preview.
- Jeder neue Speicherzugriff muss einen Bereich wählen. `s3` gibt es nicht
  mehr, ein vergessener Aufruf fällt beim ersten Test auf.
- Bis Schritt 4 liegen Dokumente doppelt vor, die alte Kopie im Medienbucket.
  Löschungen treffen beide.
- `apps/studio/docs/media.md` beschreibt künftig zwei Disks; der Satz
  „Nothing else" über die `s3`-Disk fällt.

## Anhang: Speicherzugriffe

Stand `d5b32e9a`. Op: L lesen, E Existenzprüfung, S schreiben, D löschen,
U signierter Link. **beide** = braucht beide Bereiche, **unklar** = Pfad nicht
eindeutig zuzuordnen oder mit Befund.

### App-Code (`apps/studio/app`)

| Datei:Zeile | Schlüssel | Op | Bereich | Hinweis |
|---|---|---|---|---|
| `Providers/AppServiceProvider.php:137` | `S3Client`-Singleton aus `s3` | – | media | trägt alle Rohzugriffe unten |
| `Media/Services/MultipartUploadGateway.php:25–147` | `quarantine/…`, `galleries/…/zips/…`, `exports/<studio>/…` | S, D | media | Bucket aus `filesystems.disks.s3.bucket` |
| `Media/Console/Commands/ReapIncompleteMultipartUploads.php:33` | `quarantine/` | D | media | Artisan, täglich geplant |
| `Gallery/Actions/StartOrResumeMultipartUpload.php:68` | `quarantine/<upload>/<datei>` | S | media | über Gateway |
| `Gallery/Actions/IngestCompletedUpload.php:67` | `quarantine/…` → `galleries/<studio>/<galerie>/{originals,derivatives}/…` | L, S, D | media | Job `ProcessIngestedAsset` |
| `Gallery/Actions/CopyAssetToGallery.php:29` | `galleries/…/originals/…` | L, S | media | |
| `Gallery/Actions/BuildGalleryZip.php:72` | `galleries/…/zips/<build>/…part-N.zip` | L, S | media | Job `BuildZip`; `stream()` auch für Studio-Export |
| `Gallery/Http/Controllers/DownloadZipPartController.php:75` | ZIP-Teil | L | media | roher `S3Client`, Range |
| `Gallery/Http/Controllers/GalleryImageDownloadController.php:67` | Asset-Original | L | media | |
| `Gallery/Http/Controllers/GalleryAssetController.php:104` | Asset-Original | U | media | einziger signierter Link auf Galeriebytes |
| `Gallery/Http/Controllers/GalleryAssetController.php:135` | `variants/…` | L, S | media | über `ImageVariant::deliver` |
| `Gallery/Http/Controllers/GalleryImageController.php:44` | `variants/…` | L, S | media | |
| `Gallery/Http/Controllers/GalleryDraftImageController.php:53` | `variants/…` | L, S | media | Wasserzeichen aus `GalleryWatermark` |
| `Gallery/Http/Controllers/GalleryMailImageController.php:20` | `variants/…` | L, S | media | Bild im Mailtext |
| `Gallery/Http/Controllers/GalleryHomeCoverController.php:34` | `variants/…` | L, S | media | |
| `Media/Support/ImageVariant.php:95` | `variants/<w>/<fmt>/[<mark>/]<key>.<fmt>` | E, L, S | media | **unklar**: von keiner Löschung erfasst (Befund 4) |
| `Gallery/Support/GalleryWatermark.php:27` | `branding/<studio>/logo.*` | E, L | documents | **beide**: Medienpfad liest Dokument |
| `Gallery/Actions/DeleteGallery.php:32` | `exports/galleries/<galerie>.json` | S | documents | **beide**; **unklar**: ohne Studio im Pfad, `DeleteTenant` erreicht es nicht |
| `Gallery/Actions/DeleteGallery.php:34` | `galleries/<studio>/<galerie>/` | – | media | an Job übergeben |
| `Gallery/Jobs/PurgeGalleryObjects.php:29` | Präfix + verstreute Schlüssel | D | media | |
| `Privacy/Actions/EraseContactDsgvo.php:219` | `legacy-documents/…` | D | documents | **beide** (Datei gesamt) |
| `Privacy/Actions/EraseContactDsgvo.php:259` | Angebots-Original `legacy-documents/…` | D | documents | |
| `Privacy/Actions/EraseContactDsgvo.php:274` | Assets, Ableitungen, Uploads, ZIP-Teile | D | media | `variants/` fehlt (Befund 4) |
| `Privacy/Actions/DeleteTenant.php:56` | `form-instance-files/<feld>/` | D | documents | |
| `Privacy/Actions/DeleteTenant.php:61` | `<präfix>/<studio>` auf `local`, `s3` | D | **beide** | künftig `local`, `documents`, `media`; `variants/`, `exports/galleries/`, `quarantine/` ungetroffen |
| `Privacy/Actions/PackStudioExport.php:59` | `exports/<studio>/<export>.zip` | S | media | **beide**; Abweichung vom Ticket |
| `Privacy/Actions/PackStudioExport.php:195` | PDFs, Originale | L | documents | |
| `Privacy/Actions/PackStudioExport.php:226` | Galerie-Originale | L | media | |
| `Privacy/Models/StudioExport.php:83` | Export-ZIP | D | media | `model:prune` |
| `Settings/Http/Controllers/StudioExportController.php:47` | Export-ZIP | U | media | signierter Link |
| `Payments/Jobs/RenderInvoiceJob.php:46,58` | `invoices/<studio>/<rechnung>.pdf` | E, S | documents | rendert neu bei Fehlen (Befund 1) |
| `Payments/Jobs/RenderCreditNoteJob.php:39,45` | `credit-notes/<studio>/<gutschrift>.pdf` | E, S | documents | wie oben |
| `Payments/Support/StoredPdf.php:17,63` | `pdf_path` | E, L | documents | rendert neu bei Fehlen; Mailanhang über `AttachesInvoicePdf` |
| `Payments/Support/MergeDataSnapshot.php:34` | `<pdf_path>.json` | E, L, S | documents | friert neu ein bei Fehlen |
| `Payments/Support/MergeDataSnapshot.php:62` | `<pdf_path>.json` | L | documents | Portal-Rechnungsseite (#992), `RenderInvoicePdf` |
| `Payments/Http/Controllers/InvoiceController.php:565` | `<pdf_path>.json` | E | documents | |
| `Payments/Notifications/CreditNoteSent.php:45` | `credit-notes/…` | E, L | documents | Mailanhang |
| `Payments/Actions/DeleteImportedInvoice.php:53` | `legacy-documents/…` | D | documents | |
| `Payments/Actions/DeleteImportedCreditNote.php:27` | `legacy-documents/…` | D | documents | |
| `Quotes/Actions/DeleteImportedQuote.php:28` | `legacy-documents/…` | D | documents | |
| `Documents/Actions/AttachOriginalFile.php:60,65` | `legacy-documents/<studio>/<id>-<hash>.<ext>` | S, D | documents | Import von Rechnung, Gutschrift, Angebot, Altdokument |
| `Documents/Actions/DeleteLegacyDocument.php:21` | `legacy-documents/…` | D | documents | |
| `Documents/Support/OriginalDownload.php:18` | `file_path` | L | documents | |
| `Documents/Http/OriginalPreview.php:60` | `file_path` | L | documents | |
| `Documents/Support/DocumentRenderer.php:36` | `branding/<studio>/logo.*` | E, L | documents | Logo in jedem PDF |
| `Contracts/Actions/EnsureContractArtifact.php:78` | `contracts/<studio>/<vertrag>.pdf` | S | documents | rendert, wenn `hasArtifact()` falsch |
| `Contracts/Models/Contract.php:121` | `artifact_path` | E | documents | `hasArtifact()` |
| `Contracts/Actions/SignContract.php:43` | `artifact_path` | L | documents | Hash der Unterschrift; Unterschrift selbst ist eine DB-Zeile |
| `Contracts/Http/Controllers/ContractController.php:282` | `artifact_path` | L | documents | |
| `Portal/Http/Controllers/ContractController.php:139` | `artifact_path` | L | documents | Portal |
| `Crm/Models/FormInstanceField.php:191` | `form-instance-files/<feld>/<cuid>.<ext>` | S | documents | ohne Studio im Pfad |
| `Crm/Models/FormInstanceFile.php:47` | `path` | D | documents | |
| `Crm/Actions/SyncFormInstanceFields.php:58` | `path` | D | documents | |
| `Crm/Http/Controllers/FormInstanceController.php:273` | `path` | L | documents | |
| `Portal/Http/Controllers/QuestionnaireController.php:177` | `path` | L | documents | Portal |
| `Settings/Actions/StoreStudioLogo.php:31,34,38` | `branding/<studio>/logo.{svg,webp}` | S, D | documents | gleicher Schlüssel wird überschrieben |
| `Settings/Actions/UpdatePortalContactAvatar.php:37,41` | `branding/<studio>/kontakt.webp` | S, D | documents | gleicher Schlüssel wird überschrieben |
| `Settings/Support/LogoResponse.php:21` | `logo_path` | L | documents | Portal und Galerie-Startseite |
| `Settings/Http/Controllers/PortalSettingsController.php:306` | Kontaktbild | L | documents | |
| `Portal/Http/Controllers/BrandingController.php:41` | Kontaktbild | L | documents | |
| `Catalog/Http/Controllers/PackageController.php:209,215` | `catalog/<studio>/<zufall>.<ext>` | S, D | documents | |
| `Catalog/Http/Controllers/PackageController.php:258` | `showcase/<studio>/<paket>/…` | L | documents | |
| `Catalog/Http/Controllers/PackageController.php:267` | `catalog/…` | L | documents | |
| `Catalog/Models/PackageItem.php:49` | `catalog/…` → `catalog/…` | L, S | documents | `copy` |
| `Media/Concerns/HasShowcaseImages.php:37,51,69` | `showcase/<studio>/<paket\|angebot>/<zufall>.webp` | S, D, L | documents | `copy` bei Angebot aus Paket, Duplikat, Revision |
| `Quotes/Http/Controllers/QuoteController.php:355,370` | `showcase/…`, `catalog/…` | L | documents | |
| `Portal/Http/Controllers/QuoteController.php:105,120` | `showcase/…`, `catalog/…` | L | documents | Portal |
| `Portal/Http/Controllers/QuoteShareController.php:73,82` | `showcase/…`, `catalog/…` | L | documents | geteiltes Angebot |
| `Portal/Http/Controllers/ServiceController.php:92` | `packages.portal_image_path` | L | documents | **unklar**: kein Code schreibt die Spalte |

Kein Speicherzugriff, obwohl der Name danach klingt: `Support/LiveUpdate.php:143`
(`portal/…` ist ein Mercure-Topic), `Documents/Support/MergeFieldVocabulary.php:74`
(Beispielwert). Die Galerie-App (`apps/gallery`) greift nicht auf den Speicher
zu, sie holt das Logo über die Portal-URL.

### Seeder, Tests, e2e

| Datei | Schlüssel | Op | Bereich |
|---|---|---|---|
| `database/seeders/DemoContentSeeder.php:487` | `galleries/<studio>/<galerie>/demo/…` | S | media |
| `database/seeders/E2eSeeder.php:378` | `galleries/e2e/<galerie>/…` | S | media |
| `database/seeders/MarketingScreenshotSeeder.php:176` | `galleries/marketing/<galerie>/…` | S | media |
| `tests/Pest.php` (`creditableInstallment`, `renderedContract`, `completedUpload`, `mockS3Client`) | wie App | – | **beide**: Helfer fälschen `s3` |
| 91 Dateien unter `tests/` (Payments 20, Gallery 17, Portal 9, Media 7, Contracts 6, Crm 6, Integration 6, Automation 5, Quotes 5, Settings 5, Documents 2, Catalog 1, Seeders 1) | – | – | je nach getestetem Code; Privacy-Tests über `Pest.php` |
| `tests/e2e/gallery-record.spec.ts` | – | – | media; erwartet erreichbares RustFS |

### Infrastruktur

| Datei | Inhalt | Bereich |
|---|---|---|
| `docker-compose.yml:27–36,124–129,413–446,485` | `rustfs`, `rustfs-init`, Bucket `media`, feste Zugangsdaten an `php` und `worker` | media; Dokumentdienst kommt dazu |
| `docker-compose.coolify.yml:15–19` und je App-Dienst, `358–396` | `rustfs` mit Domain, `rustfs-init`, `AWS_*` aus Magic Envs; Web-Dienste mit öffentlicher, Horizon/Scheduler/Migrate mit interner URL | media; Dokumentdienst kommt dazu |
| `docker-compose.coolify.preview.yml:16–50` und je App-Dienst | wie oben | media; Dokumentdienst kommt dazu |
| `docker/app/Dockerfile:151–153` | `FILESYSTEM_DISK=s3`, Region, Pfadstil | wird `media` |
| `.github/workflows/ci.yml:327–382` | RustFS-Service, `AWS_ENDPOINT` in `.env`, Bucket `media` per `curl` | **beide**: zweiter Service und Bucket |
| `apps/studio/.env.example:63–74` | `AWS_*` | `DOCUMENTS_*` kommt dazu |
| `dev-server.sh:32`, `factory/serve.sh:25,41` | startet `rustfs rustfs-init`, Ports | **beide**: Dokumentdienst mitstarten |
| `README.md:70,102,112` | Dienstliste, Port, Konsole | Doku |
| `docker/app/check-coolify-compose.php` | prüft Coolify-Regeln | kein Eingriff; neue Magic Envs ohne Unterstrich im Bezeichner |
