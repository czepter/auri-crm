# AURIC-826: Umsetzungsplan MwSt

Gehört zu [ADR-0006](0006-ein-rechenkern-fuer-die-mwst.md). Stand 2027-01-01, nur Planung.

## 1. Ausgangslage

**Baubasis.** `origin/feat/v0.28.0` steht auf `ed8c18668`. Der lokale Zweig `fix/v0.28.0-618-audit` (`f62602d73`) liegt 237 Commits davor und ist nicht gepusht. Er hat Gutschrift, Erstattung und Abwicklung neu gebaut und enthält die Spalten `credit_notes.tax_lines`, `credited_item_ids` und `refund_amount`. Gebaut wird auf diesem Stand. Auf `ed8c18668` entstünde Paket 4 doppelt. Alle Angaben unten beziehen sich auf `f62602d73`, Pfade relativ zu `apps/studio`.

**Wo heute gerechnet wird**

| Stelle | Was | Künftig |
|---|---|---|
| `app/Quotes/Support/VatLines.php`, `DiscountCalculator.php` | MwSt je Satz, Brutto zerlegen, Rabatt verteilen | `VatLines` geht in `App\Tax` auf, Rabatt bleibt |
| `app/Quotes/Models/Quote.php` (`computeVat`, `vatLines`, `subtotal`) | rechnet bei jedem Lesen | liest `quotes.tax_lines` |
| `app/Quotes/Actions/AcceptQuote.php`, `RenderQuotePdf.php::payable`, `Support/QuoteRange.php`, `Data/QuoteData.php` | eigene MwSt für Auswahl, Spanne und Vorschau | fragt den Kern |
| `app/Payments/Support/InvoiceFigures.php` (3.160 Zeilen) | `forGross`, `forFinal`, `forInstallment`, `forPositions`, `share`, `itemBreakdown`, `allocateCreditLedger` | liest gespeicherte Zeilen |
| `app/Payments/Support/QuoteLines.php` (`remainingForFinal`, `offeredEntries`, `freeInvoiceBilling`) | dritte Verteilung von Rabatt und MwSt | offener Rest aus Positionszeilen |
| `app/Payments/Actions/IssueInvoice.php:185,210` | Status kommt bei Raten aus dem Angebot, mit freien Positionen aus den Einstellungen: Mischbeleg möglich | Status je Beleg aus dem Kern |
| `app/Payments/Actions/IssueCreditNote.php` (2.682 Zeilen) | verteilt beim Lesen zurück, sperrt Teilgutschriften bei gemischten Sätzen | schreibt je Position |
| `resources/js/lib/quoteTotals.ts`, `admin/lib/quoteSummary.ts`, `admin/lib/invoiceImport.ts`, `Invoices/Create.vue`, Portal `QuoteSlider.vue`, `Services/Show.vue` | Nachbau im Browser | zeigt Serverwerte |

**Nicht belegt**

- Die Ursache der 422 beim Abschluss zweier bezahlter Raten ist nicht nachgestellt. Verdacht: `assertPriorTaxLinesProvable` oder die Obergrenze aus `installmentSettlementCap`. Paket 4 beginnt mit dem roten Test.
- Die fünf bereits roten Tests aus dem Ticket sind nicht geprüft. Vor Paket 1 die Suite auf der Baubasis laufen lassen und die Namen festhalten.

## 2. Rechenregeln

Cent und Basispunkte, kaufmännisch gerundet, bei negativen Werten spiegelbildlich. `MwSt(b, s) = b − runden(b / (1 + s))`.

| Nr. | Regel |
|---|---|
| R1 | **Nettopreise:** Netto je Satzart summieren, Rabatt verteilen, MwSt aus der Summe. |
| R2 | **Bruttopreise:** Brutto je Satzart summieren, MwSt herausrechnen. Der Endpreis bleibt. §19-Preise sind Endpreise und zählen als Brutto. |
| R3 | **Soll:** Brutto je Satzart des Angebots. Ändert sich Status oder Satz, bleibt das Brutto, die MwSt wird neu herausgerechnet. Das Angebot selbst wird nie umgeschrieben. |
| R4 | **Rate:** Betrag auf die Satzarten verteilen, gewichtet nach offenem Rest (Soll minus gebucht), größter Rest zuerst. MwSt = `MwSt(gebucht + Anteil) − gebuchte MwSt`, gezählt über Belege mit gleichem Satz. |
| R5 | **Schlussrechnung:** MwSt = `MwSt(Soll)` zum geltenden Satz minus MwSt aller früheren Belege. §19-Raten mindern nur den Zahlbetrag. Bei bestätigter Abweichung wird das Soll vorher im Verhältnis der Satzarten angepasst. |
| R6 | **Gebucht:** Zeilen nicht stornierter Rechnungen minus Zeilen ihrer Gutschriften, gelesen nach den Sperren. |
| R7 | **Position:** MwSt innerhalb einer Satzart fortlaufend verteilen, die letzte Position schließt auf die Satzzeile. |
| R8 | **Gutschrift:** Betrag auf die Satzarten der Position nach offenem Rest, MwSt fortlaufend im Verhältnis zur gespeicherten MwSt. Voll gutgeschrieben heißt genau die MwSt der Rechnung. |
| R9 | **Beleg:** Summe der Steuerzeilen = Zahlbetrag + angerechnete §19-Zahlungen. |

Nachgerechnet mit einem Wegwerfskript: alle Zahlen in Abschnitt 5 sowie R4 und R8 über rund 236.000 zufällige Anteile. Summe je Satz gleich Soll, kein Anteil negativ, MwSt je Rate höchstens 1 Cent neben der Einzelrechnung.

Ausnahme: Sinkt der Satz nach einer hohen Anzahlung, kann die MwSt der Schlussrechnung negativ werden (950 € zu 21 %, Rest 50 € zu 19 %: −5,22 €). Das ist die Berichtigung der Anzahlung und darf nicht per Check verboten sein.

## 3. Datenmodell und Migrationen

Alle Migrationen sind additiv. Auf `invoices`, `invoice_items` und `credit_notes` läuft kein `update`.

| Tabelle | Änderung | Bestand |
|---|---|---|
| `tax_rates` neu | `tenant_id`, `category` (`standard`, `reduced`), `rate`, `valid_from`; unique je Mandant, Satzart, Datum | `standard` = bisheriger Satz des Studios, `reduced` = 700, gültig ab 1970-01-01 |
| `studio_settings` | `taxed_since` date null, `prices_include_vat` bool, `zero_rate_note` text null | `prices_include_vat` = true bei §19, sonst false |
| `catalog_items`, `package_items`, `quote_items` | `tax_category` | 1900 oder leer wird `standard`, 700 `reduced`, 0 `zero`. Bei anderen Werten bricht die Migration mit Liste ab. |
| `quotes` | `prices_include_vat` bool; `tax_lines` gibt es schon, wird ab jetzt beim Senden und Annehmen gefüllt | true, wo `vat_mode` §19 ist, und bei Entwürfen eines §19-Studios. Eigene Angebote ohne `tax_lines` liest der Kern über ihre Positionen. |
| `invoices` | `prices_include_vat` bool null, `offset_amount` int null, `service_on` date null, `zero_rate_note` text null | null |
| `invoice_items` | `tax_category` null, `tax_lines` jsonb null: `[{category, rate, net, vat}]` | null |
| `credit_note_items` neu | `credit_note_id`, `invoice_item_id`, `payment_installment_id`, `amount`, `refund_amount`, `tax_lines`; unique über die drei Schlüssel | leer |

`payment_installment_id` in `credit_note_items` ist die Rate, deren Geld zurückgeht. `credit_notes.amount` bleibt die Steuerkorrektur, `refund_amount` der Geldfluss. `credited_item_ids` wird für neue Gutschriften nicht mehr geschrieben.

**Schutz in der Datenbank**

- `studio_settings`: Check `taxed_since is null or vat_mode = 'standard'`; Trigger, der `taxed_since` nach dem Setzen nicht mehr leeren oder ändern lässt.
- `invoices`: Check `offset_amount is null or offset_amount >= 0`; Check, dass ein §19-Beleg mit gefülltem `offset_amount` den Wert 0 und nur Zeilen ohne MwSt hat. Neue Belege setzen `offset_amount` immer (0 ohne Anrechnung), alte Zeilen bleiben so änderbar.
- `credit_note_items`: Check `0 <= refund_amount and refund_amount <= amount`.

**Alte Belege**

- Anzeige und PDF lesen wie bisher `invoices.tax_lines` und die eingefrorenen Druckdaten.
- Fehlen Positionszeilen (alte und importierte Rechnungen), verteilt der Kern die Satzzeilen des Kopfes nach R7 auf die Positionen, ohne zu schreiben.
- Hat eine Rechnung eine alte Gutschrift ohne `credit_note_items`, ist eine weitere eigene Gutschrift gesperrt, mit der vorhandenen Meldung `creditNoteRemainderTaxUnclear`. Je Rate zählt die alte Gutschrift anteilig zum Ratenbetrag.

## 4. Schnittstellen

### Kern

`App\Tax` steht in `tests/Arch/LayeringTest.php` ganz links in `$modules`. `StudioSettings` liegt im Kernel und darf `App\Tax` nicht nutzen; `effectiveVatRate()` wandert deshalb in den Kern.

```php
enum TaxCategory: string { case Standard = 'standard'; case Reduced = 'reduced'; case Zero = 'zero'; }

final readonly class TaxLine { public TaxCategory $category; public int $rate, $net, $vat; }

// Status, Sätze und Hinweistexte eines Belegs
final readonly class TaxContext {
    public static function for(CarbonInterface $issuedOn, ?CarbonInterface $serviceOn = null): self;
}

final class TaxCalculator {
    /** R1, R2, R7: Zeilen je Position und je Satzart */
    public function price(array $lines, bool $includesVat, ?Discount $discount, TaxContext $context): Priced;
    /** R3 @param array<string, int> $grossByCategory */
    public function reprice(array $grossByCategory, TaxContext $context): array;
    /** R4 */
    public function installment(int $amount, array $target, Booked $booked, TaxContext $context): array;
    /** R5: Steuerzeilen und angerechneter Betrag */
    public function final(int $amount, array $target, Booked $booked, TaxContext $context): FinalTax;
    /** R8 */
    public function credit(array $invoiced, array $credited, int $amount): array;
}
```

Der Rechner kennt keine Modelle. `App\Payments\Support\BookedTax` liest R6 aus der Datenbank. `InvoiceFigures` bleibt als Leser mit den Namen `forInvoice`, `forCreditNote`, `deposits`, damit Layouts und Export unverändert aufrufen.

- Status: `taxed_since` leer, dann `vat_mode`; sonst entscheidet das Leistungsdatum. Eine Leistung vor dem Wechsel bleibt §19.
- Satz: Leistungsdatum.
- Leistungsdatum: Vollendung der Leistung, Feld `invoices.service_on`. Vorbelegt mit der Bildübergabe (veröffentlichte Galerie), sonst Shooting-Termin; vom Studio änderbar. Ohne beides wird nicht ohne Eingabe ausgestellt (422 `service_on`).

### Studio, REST, MCP

| Aufruf | Änderung |
|---|---|
| `PATCH /einstellungen/ust` | schreibt über eine Aktion `ChangeTaxStatus`; zurück zu §19 gibt 422. `UpdateStudioSetting` lehnt `vat_mode` und Sätze ab. „gültig ab“ Pflicht, heute oder rückwirkend: 1. Januar, sonst nur mit `vat_limit_exceeded`. Bereits ausgestellte §19-Rechnungen mit Leistungsdatum ab diesem Tag bleiben unverändert und werden aufgelistet; korrigiert wird vom Studio selbst. |
| Erstwahl §19 | bleibt frei, solange keine eigene besteuerte Rechnung existiert (`standard` ist der Startwert der Datenbank). |
| REST und MCP Einstellungen | bleiben lesend: `vatMode`, `vatRate` aus dem Kern, neu `pricesIncludeVat`, `taxedSince`, `taxRates`. Es gibt keinen Schreibweg, ein Test hält das fest. |
| `POST /invoices`, Entwürfe, Angebote, Pakete, Nachtrag und ihre MCP-Werkzeuge | `items.*.tax_category`; `vat_rate` ist `prohibited`. Neben `installment_id` sind beide verboten. |
| Import von Rechnung, Angebot, Gutschrift | behält Zahlensätze und `tax_lines`. |
| Angebot, Paket, Rechnung schreiben | `prices_include_vat` muss zum Studio oder Dokument passen, sonst 422. Fehlt es in der API, gilt der Modus des Studios. |
| `POST /invoices/{invoice}/credit-notes` | `positions`, `amount`, `refund_amount` bleiben; `amount` zusammen mit `positions` darf kleiner sein als deren Summe. `positions` gilt auch bei gemischten Sätzen. |
| Vorschau | `…/gutschrift/berechnen` und `/rechnungen/vorschau` gibt es. Neu: Angebotseditor, Portal-Regler, Paketvorschau, Import. Alle geben Zeilen, Netto, MwSt und Brutto zurück. |

**Sperren.** Ausstellen und Gutschrift sperren zuerst den Vorgang, danach gilt die Reihenfolge aus `ensureQuotePartsOpen`. Ausstellen nimmt die Zeile in `studio_settings` mit `for share`, der Wechsel mit `for update`. Die Doppelklick-Sperre über `request_token` und `settlement_key` bleibt.

### Anrechnung von §19-Raten

Steht eine Schlussrechnung mit `offset_amount > 0`:

- Die angerechneten §19-Rechnungen und die Schlussrechnung nehmen Gutschriften an, jede bis zu dem auf ihr bezahlten Geld.
- Die Steuer steht nur auf der Schlussrechnung. Eine Gutschrift korrigiert den Anteil der Rechnung, auf der sie gebucht wird; die Anteile ergeben centgenau die Schlussrechnung (`InvoiceFigures::forCredit`).
- Das Geld geht auf dem Weg zurück, auf dem es kam. Abschluss und Stripe laufen je Rechnung wie ohne Anrechnung.
- Ein Storno der Schlussrechnung hebt die Anrechnung auf. Nach einer Gutschrift mit MwSt auf einer angerechneten Rechnung ist er gesperrt.

## 5. Fallmatrix

### 5a. Zustand und Aktion

| Zustand | Rate ausstellen | Schlussrechnung | Freie Rechnung | Gutschrift, Abschluss |
|---|---|---|---|---|
| **Z1** besteuert, ein Satz | R4 | R5, Abzug mit MwSt je Anzahlung | R1 oder R2 | R8, Grenze bezahlt − erstattet |
| **Z2** besteuert, 19 / 7 / 0 | R4 je Satzart, Rate ohne eigenen Satz | R5 je Satzart | Satzart je Position, Sätze getrennt | wie Z1, auch teilweise und je Position |
| **Z3** §19 | Satz 0, §19-Hinweis | wie Rate, Abzug ohne MwSt | Satz 0, auch bei Satzart 0 kein zweiter Hinweis | ohne MwSt |
| **Z4** §19-Raten, dann Wechsel | besteuert, Brutto bleibt | ganzes Soll besteuert, §19-Raten angerechnet | besteuert | §19-Rate: ohne MwSt, solange keine Schlussrechnung steht |
| **Z5** Schlussrechnung mit Anrechnung steht | gesperrt wie heute | vorhanden | besteuert | je Rechnung, mit MwSt-Anteil der Schlussrechnung |
| **Z6** Satz ändert sich nach der Anzahlung | neuer Satz auf den neuen Betrag | Soll zum neuen Satz minus gebuchte MwSt | Satz nach Leistungsdatum | Satz der gespeicherten Zeile |
| **Z7** Preise mit MwSt | wie Z1 und Z2, Soll ist der Endpreis | trifft den Endpreis | R2 | wie Z1 |
| **Z8** alt oder importiert | entfällt | zählt als gebucht über Kopfzeilen | entfällt | aus Kopfzeilen nach R7; gesperrt nach alter Gutschrift |

| Zustand | Angebot | Storno | Wechsel zu besteuert | Wechsel zu §19 |
|---|---|---|---|---|
| **Z1, Z2** | Zeilen beim Senden und Annehmen eingefroren | gibt den Anteil frei, nächste Rate schließt | schon erfolgt | 422, sobald eine eigene besteuerte Rechnung existiert |
| **Z3** | Endpreis, §19-Hinweis | wie Z1 | erlaubt, Datum wird gespeichert | schon erfolgt |
| **Z4** | gesendete bleiben wie gesendet, Entwürfe zeigen denselben Endpreis mit enthaltener MwSt | wie Z1 | schon erfolgt | 422 und Datenbank |
| **Z5** | angenommen, unverändert | hebt die Anrechnung auf, nur ohne eigene Zahlung | schon erfolgt | 422 und Datenbank |
| **Z6** | gesendete behalten den Endpreis | wie Z1 | schon erfolgt | wie Z1 |
| **Z7** | Endpreis centgenau | wie Z1 | schon erfolgt | wie Z1 |
| **Z8** | Import behält Papierwerte | wie heute | unberührt | zählt nicht als eigene Rechnung |

### 5b. Aktion und Stelle

Jede Stelle zeigt dieselben gespeicherten Zeilen. „Kern“ heißt Vorschau vom Server, „gespeichert“ heißt gelesen.

| Aktion | Studio | PDF | Portal | Mail | REST, MCP | Export, Bericht |
|---|---|---|---|---|---|---|
| Angebot bearbeiten | Kern | Kern | entfällt | entfällt | Kern | entfällt |
| Angebot gesendet, mit Regler | Kern | Kern (Spanne) | Kern | gespeichert | Kern | entfällt |
| Angebot angenommen | gespeichert | gespeichert | gespeichert | gespeichert | gespeichert | Pipeline: Netto |
| Rechnung, Vorschau | Kern | Kern | entfällt | entfällt | 422 wie beim Ausstellen | entfällt |
| Rechnung, ausgestellt | gespeichert | Druckdaten | gespeichert, Zahlbetrag | Zahlbetrag | gespeichert, `offsetAmount` | je Satz eine Zeile |
| Schlussrechnung mit Anrechnung | Summe, angerechnet, Zahlbetrag | ganze Leistung, §19-Raten „ohne USt“ abgezogen | Zahlbetrag | Zahlbetrag | `taxLines`, `offsetAmount` | Spalten „Angerechnet“ und „Zahlbetrag“; Bericht zählt Raten, nicht doppelt |
| Gutschrift | Kern, danach gespeichert | je Satz | Erstattung | Betrag, Erstattung | gespeichert | eigene Zeile mit MwSt je Satz |
| Plan abschließen | Kern, Vorschlag wird angenommen | je Gutschrift | Restbetrag | wie Gutschrift | gleiche Aktion | wie Gutschrift |
| Steuerstatus | Dialog mit Datum | entfällt | entfällt | entfällt | nur lesen | entfällt |
| Katalog, Paket, Anfrage-Antwort | Preis im Studiomodus | entfällt | „inkl.“ oder „zzgl.“ vom Server | Preis vom Server | `pricesIncludeVat` | entfällt |

### 5c. Sollwerte

Basis: 1.000 € zu 19 % und 100 € zu 7 %, brutto. Spalten: Brutto / MwSt.

| Nr. | Fall | Soll |
|---|---|---|
| C1 | Basis, Raten 550 + 550 | je Rate 79,83 (19 %) und 3,27 (7 %); gesamt 159,66 und 6,54 |
| C2 | 100 € zu 19 %, 50 + 50 | 7,98 und 7,99 |
| C3 | 100 € zu 19 %, 33,33 + 33,33 + 33,34 | 5,32, 5,32, 5,33 |
| C4 | C2, zweite Rate zuerst ausgestellt | 7,98 zuerst, 7,99 schließt |
| C5 | 1.000 € gebucht, dazu 200 € zu 19 % | 31,94 auf 200 |
| C6 | Basis, Rate 1 steht, dazu 50 € zu 0 % | Rate 2: 600, MwSt 79,83 + 3,27 + 0 |
| C7 | Rate 550 voll gutgeschrieben | 500 / 79,83 und 50 / 3,27 |
| C8 | Rate 550, erst 200, dann 350 | 181,82 / 29,03 und 18,18 / 1,19; dann 318,18 / 50,80 und 31,82 / 2,08 |
| C9 | Abschluss zweier bezahlter Raten mit vorgeschlagenen Beträgen | keine 422, zusammen 159,66 und 6,54 |
| C10 | 1.000 € §19, Rate 550 bezahlt, Wechsel, Schlussrechnung | 840,34 + 159,66 = 1.000; angerechnet 550; Zahlbetrag 450 |
| C11 | C10 mit besteuerter Zwischenrate 300 | Zwischenrate 252,10 + 47,90; Schluss 588,24 + 111,76 = 700; angerechnet 550; Zahlbetrag 150 |
| C12 | C10 bezahlt, erst 450, dann 550 gutgeschrieben | MwSt 71,85 und 87,81, zusammen 159,66 |
| C13 | 1.000 €, Anzahlung 550 zu 19 %, Satz steigt auf 21 % | 87,82 und Schluss 85,73, zusammen 173,55 |
| C14 | Endpreis 99,99 € zu 19 %, Preise mit MwSt | 84,03 + 15,96 |
| C15 | 3 × 33,33 € Endpreis, mit MwSt gepflegt | 99,99; aus dem Netto 28,01 wären es 100,00 |
| C16 | §19-Rate und freie Position zu 19 % auf einer Rechnung, nach dem Wechsel | alles besteuert, ein Status |
| C17 | Doppelklick oder zwei Tabs auf Gutschrift | eine Gutschrift, eine Erstattung |
| C18 | Ausstellen und Wechsel gleichzeitig | §19-Beleg vor dem Wechsel oder besteuerter danach, nie gemischt |
| C19 | 0-%-Position ohne Befreiungsgrund | Ausstellen gibt 422 |

## 6. Arbeitspakete

Je Paket zuerst die roten Tests, dann der Code. Umsetzung durch Sonnet, Review durch Opus. Größe: S wenige Dateien, M eine Domäne, L mehrere Domänen mit Oberfläche und API. Die Pakete 5 bis 8 gehen nur zusammen raus: Ohne Paket 7 kennen Entwürfe den Endpreis nach dem Wechsel nicht.

| Nr. | Paket | Rote Tests zuerst | Umfang | Größe | Risiko |
|---|---|---|---|---|---|
| 0 | Baubasis | Suite laufen lassen, rote Tests notieren | `f62602d73` als Basis freigeben | S | niedrig |
| 1 | Rechenkern | Unit `Tax/TaxCalculatorTest`: C1 bis C8, C10 bis C15; Zufallstest für R4 und R8 | `App\Tax`, Eintrag im LayeringTest, noch ohne Aufrufer | M | niedrig |
| 2 | Satzart und Sätze | Rate mit `vat_rate` oder `tax_category` gibt 422 in Studio, REST, MCP; Satz nach Datum; 7 % am Produkt kommt bis zur Rechnung | `tax_rates`, `tax_category`, Regeln, `VatRateSelect`, Katalog mit Satzart, Einstellungen mit Gültigkeitsdatum | M | mittel |
| 3 | MwSt je Position | C1 bis C6 über `IssueInvoice`; Positionszeilen ergeben den Kopf; alte Rechnung und ihr PDF unverändert | `invoice_items.tax_lines`, `BookedTax`, `quotes.tax_lines`, `forFinal` und `remainingForFinal` auf R4 und R5 | L | hoch |
| 4 | Gutschrift und Erstattung | C7, C8, C9, C17; Teilgutschrift bei gemischten Sätzen in Studio, REST, MCP; Überweisung und Stripe | `credit_note_items`, `IssueCreditNote`, `SettlePaymentPlan`, `CancelInvoice`; `allocateCreditLedger` wird eine Summe | L | hoch |
| 5 | Statuswechsel und Anrechnung | C10, C11, C12, C16, C18; Rückwechsel in Studio, per Tinker und per SQL abgelehnt | `ChangeTaxStatus`, `taxed_since`, `offset_amount`, Trigger, PDF-Abzug, Gutschrift über die Schlussrechnung | L | hoch |
| 6 | Server rechnet für alle Stellen | Vorschau gleich gespeichertem Ergebnis für Editor, Regler, Paket, Import; Suche im JS nach MwSt-Rechnung bleibt leer | Vorschau-Endpunkte, `quoteTotals.ts` und Verwandte ausbauen, Mail- und Merge-Felder | L | mittel |
| 7 | Preismodus | C14, C15; Umschalten mit offenem alten Formular gibt 422; Wechsel aus §19 lässt Endpreise stehen | `prices_include_vat`, Umrechnung von Katalog und Paketen in einer Transaktion, `Quote::subtotal`, Beschriftungen | L | hoch |
| 8 | 0 % und Befreiungsgrund | C6, C19; drei Sätze getrennt auf PDF und Export | `zero_rate_note` in Einstellungen und auf dem Beleg, Auswahl 0 % in Angebot, Paket, Rechnung | M | mittel |
| 9 | Abbau und Vertrag | Suche nach `VatLines`, `effectiveVatRate`, `forRatePortion` bleibt leer; Vertragstest OpenAPI | alte Rechenwege und `BackfillInvoiceVatCommand` samt Einträgen in `bootstrap/app.php` löschen, OpenAPI, `generated.d.ts`, Hilfe, Exportspalten | M | mittel |

**Vorhandene Tests.** In `CreditNoteReviewFixesTest`, `OrderCancellationCreditNoteTest`, `CreditNotePositionSelectionTest` und `CentralMoneyConsistencyTest` liegen rund 10.600 Zeilen. Geldbeträge und Sperren gegen Doppelerstattung müssen gleich bleiben. Ändern dürfen sich nur:

- Cent-Erwartungen nach R4 und R8.
- Tests, die Teilgutschriften bei gemischten Sätzen verbieten.
- Tests, die eine Gutschrift ohne Position nachträglich einer anderen Rate zuordnen. Künftig wird sie beim Ausstellen verteilt; die Summe der erstattbaren Beträge bleibt gleich.

Jede geänderte Erwartung steht im Commit mit alter und neuer Zahl.

**Unverändert:** im abgesagten Auftrag ist die Gutschrift offener Rest plus Erstattung; offene Teilzahlung im laufenden Projekt sperrt die Gutschrift; importierte Gutschrift sperrt eigene Gutschriften. **Nicht Teil:** Automatik für Nachtrag und Reduktion über Folgeraten (T5, T7, T8 und Fälle A bis C im Ticket).

## 7. Offene Fragen

Bis zur Antwort gilt der Vorschlag. Die Steuerfragen gehören vor Paket 5 an den Steuerberater.

| Nr. | Frage | Vorschlag | Wer |
|---|---|---|---|
| F1 | Leistung vor dem Wechsel erbracht, Schlussrechnung danach? | Entschieden: Status folgt dem Leistungsdatum, also §19. | erledigt |
| F2 | Bereits ausgestellte §19-Rechnungen ab dem „gültig ab“: berichtigen oder belassen? | Nicht entschieden. Nur auflisten, keine automatische Korrektur. | Steuerberater |
| F3 | Dürfen §19-Anzahlungen nur als Zahlung abgezogen werden, oder müssen sie berichtigt werden? Im Export stehen 550 € §19 und 1.000 € besteuert. | Anrechnung wie entschieden, im Export eigene Spalte. | Steuerberater |
| F4 | Welches Datum bestimmt Satz und Status? | Entschieden: Vollendung der Leistung (`service_on`). | erledigt |
| F16 | Anzahlungen vor der Leistung: gilt Satz und Status nach Zahlungseingang (§13 Abs. 1 Nr. 1a UStG) statt nach dem erwarteten Leistungsdatum? | Bis dahin `service_on`, vom Studio änderbar. | Steuerberater |
| F5 | Schlussrechnung nach Satzänderung: Die Zeile „21 %“ enthält die Berichtigung der 19-%-Anzahlung (364,27 + 85,73). Reicht das? | Ja, der Abzug mit MwSt je Anzahlung steht auf dem Beleg. | Steuerberater |
| F6 | Wortlaut des Befreiungsgrunds, einer je Studio oder je Produkt? | Ein Text je Studio, ohne Text kein Ausstellen. | Steuerberater |
| F7 | Rückwechsel zu §19? Nach § 19 Abs. 3 UStG bindet ein Verzicht mindestens fünf Kalenderjahre, ein Widerruf wirkt ab Jahresbeginn. | Gesperrt lassen, bei Bedarf eigenes Ticket. Die Annahme „zum 1.1. des Folgejahres“ gilt bei Verzicht nicht. | Auftraggeber |
| F8 | Wechsel aus Versehen? | Kein Zurück, dafür ein Bestätigungsdialog mit Datum. | Auftraggeber |
| F9 | Preise umschalten von „mit“ auf „ohne“ MwSt: Rund jeder neunte Endpreis ist netto nicht darstellbar und weicht 1 Cent ab. | Umrechnen und betroffene Preise vor dem Speichern zeigen. Angebote behalten ihren Modus. | Auftraggeber |
| F10 | Preismodus nach dem Wechsel aus §19? | „Mit MwSt“, damit Endpreise bleiben. Danach frei umschaltbar. | Auftraggeber |
| F11 | Satzart in einem §19-Studio zeigen? Ein altes Angebot mit 7-%-Produkt würde sonst mit 19 % versteuert. | Im Katalog und Paket pflegbar, im §19-Angebot mitgeführt. Ohne Angabe gilt voll. | Auftraggeber |
| F12 | Andere Sätze als 19, 7 und 0 im Bestand? | Migration bricht mit Liste ab, das Studio ordnet zu. | Auftraggeber |
| F13 | Freie §19-Rechnung über einzelne Angebotspositionen, dann Wechsel? | Zählt wie eine §19-Rate und wird angerechnet. | Steuerberater |
| F14 | Das Ticket sagt „kein Bestand“. Gibt es in Produktion ausgestellte Gutschriften? | Keine Übergangslogik. Nach alter Gutschrift ist eine weitere in Auri gesperrt. | Auftraggeber |
| F15 | `vat_rate` in der API sofort verbieten? | Ja, mit 422. Stilles Übergehen gäbe falsche MwSt. | Auftraggeber |
