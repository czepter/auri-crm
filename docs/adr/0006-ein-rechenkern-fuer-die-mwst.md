# ADR-0006: Ein Rechenkern für die MwSt

Status: vorgeschlagen, 2027-01-01 (AURIC-826). Umsetzung: [Plan und Fallmatrix](0006-plan-mwst.md).

## Kontext

Die MwSt wird an vielen Stellen gerechnet: in `VatLines`, `InvoiceFigures`, `QuoteLines`, `AcceptQuote`, `RenderQuotePdf` und noch einmal im Browser. Jede Rate rechnet sie neu aus ihrem Brutto, daher weicht die Summe der Raten um Cent vom Angebot ab. Welche Position welche MwSt trägt, steht nirgends; Gutschriften leiten es beim Lesen her. Auf einem Beleg können §19 und besteuert nebeneinander stehen.

## Entscheidung

- Die Domäne `App\Tax` ist der einzige Ort, der MwSt rechnet. Alle anderen Stellen lesen gespeicherte Steuerzeilen oder fragen den Kern.
- Der Steuerstatus gehört zum Beleg, die Satzart (voll, ermäßigt, 0) zum Produkt, der Prozentwert zu einem Datum. Eine Rate hat keinen Satz.
- Leistungsdatum ist die Vollendung der Leistung, bei Shooting-Paketen die Bildübergabe, nicht der Shooting-Tag. Es steht an der Rechnung, ist vorbelegt nur mit Übergabedatum oder Shooting-Termin und vom Studio änderbar. Fehlt beides, setzt das Studio es vor dem Ausstellen; das Rechnungsdatum ersetzt es nicht. Satz und Steuerstatus folgen ihm.
- Der Wechsel von §19 zu besteuert hat ein „gültig ab“, auch rückwirkend: der 1. Januar (freiwilliger Verzicht, §19 Abs. 3 UStG) oder ein Tag im Jahr nur mit der ausdrücklichen Bestätigung „Umsatzgrenze 100.000 EUR überschritten“. Die Grenze wird nicht berechnet. Ausgestellte Belege werden weder geändert noch neu gerechnet. §19-Rechnungen ab diesem Datum werden nur aufgelistet; ihre Behandlung ist offen.
- Erst steht die MwSt des Ganzen fest, dann wird verteilt: Jede Rate nimmt ihren Anteil vom offenen Rest je Satzart, die letzte trifft das Ganze auf den Cent.
- Rechnung und Gutschrift speichern Steuerzeilen je Position. Nach dem Ausstellen wird nur noch addiert und subtrahiert.
- Nach dem Wechsel aus §19 bleibt der Endpreis des Angebots. Die Schlussrechnung versteuert die ganze Leistung und rechnet §19-Raten als Zahlung an.
- Der Preismodus (mit oder ohne MwSt) gilt studioweit und wird je Angebot und Rechnung festgehalten.
- Neue Spalten und Tabellen sind additiv. Ausgestellte Rechnungen und Gutschriften werden nicht geändert. Null heißt: vor AURIC-826 ausgestellt.

## Alternativen

- MwSt je Rate runden und die Differenz auf der Schlussrechnung ausgleichen: Ohne Schlussrechnung und nach Gutschriften bleibt die Differenz stehen.
- Steuerstatus je Position: erlaubt den Mischbeleg, der ausgeschlossen sein soll.
- §19-Raten nach dem Wechsel stornieren und besteuert neu ausstellen: ändert bezahlte Belege und widerspricht der Anrechnung als Zahlung.
- Im Browser weiterrechnen und per Test abgleichen: bleibt eine zweite Rechnung.

## Konsequenzen

- Angebotseditor, Portal-Regler und Import holen Beträge vom Server.
- REST und MCP nehmen `tax_category` statt `vat_rate`. Das bricht bestehende Aufrufer.
- Nach einer angerechneten §19-Rate läuft jede Gutschrift über die Schlussrechnung.
- Die Sperren für Gutschriften bei gemischten Sätzen entfallen.
- Der Wechsel zurück zu §19 ist gesperrt, auch in der Datenbank.
