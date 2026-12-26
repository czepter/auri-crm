# ADR-0003: Zeitpreis in Steuer und Rechnung

Status: angenommen, 2026-12-26 (AURIC-409)

## Kontext

Ein Angebot mit Stundensatz führt die Zeit nicht als Position. Die Umsatzsteuer
wurde nur über die Positionen verteilt: Trug eine Position einen eigenen Satz,
wurden die Stunden zu diesem Satz mitversteuert. Aus den Angebotszeilen einer
Rechnung fehlte die Zeit, und weder Rechnungsposition noch Rate hielten
fest, welches Angebot sie abrechnen.

## Entscheidung

Die Zeit ist Bemessungsgrundlage zum Satz des Angebots. Drei Spalten kommen
hinzu, alle additiv und ohne Backfill:

- `quotes.vat_covers_time`: wird beim Senden wahr. Ein vor dem Update
  gesendetes Angebot bleibt falsch und behält die Steuer, die der Kunde
  gelesen und gegebenenfalls angenommen hat. Ein Backfill würde diesen Betrag
  nachträglich ändern. Entwürfe rechnen immer neu.
- `invoice_items.time_quote_id`: die Position rechnet die Zeit dieses
  Angebots ab. Ein `quote_item_id` passt nicht, weil die Zeit keine
  Angebotsposition ist.
- `payment_installments.quote_id`: ordnet die Rate dem Angebot zu, aus dem sie
  entstand. Nur so ist erkennbar, ob eine gestellte Rate die Zeit eines
  Angebots schon enthält. Die Spalte sitzt an der Rate, weil ein Plan Raten aus
  mehreren Angeboten enthalten kann.

## Folgen

- Alte Raten haben kein `quote_id`. Eine gestellte Rate ohne Zuordnung gilt
  für jedes angenommene Angebot des Projekts als Abrechnung der Zeit.
- Gesendete Angebote von vor dem Update weisen weiter die alte Aufteilung aus,
  auch in Portal, PDF, Mail und Raten. Eine Überarbeitung rechnet neu.
