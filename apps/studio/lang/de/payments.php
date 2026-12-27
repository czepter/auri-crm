<?php

return [
    // Steht am Rechnungs-Button, weil das die einzige Stelle ist, an der die
    // Angabe fällig wird — gefragt wird sie beim Einrichten nicht.
    'taxIdentifierMissing' => 'Steuernummer oder USt-IdNr. fehlt',
    'invoiceNoPrimaryContact' => 'Kein Hauptkontakt im Projekt',
    'invoicePrimaryContactErased' => 'Hauptkontakt gelöscht (DSGVO)',
    'invoiceNoRecipient' => 'Kein Empfänger',
    'invoiceRecipientErased' => 'Empfänger gelöscht (DSGVO)',

    // #408: eine bezahlte Rate ist ein Fall für die Gutschrift, nicht für
    // den Storno — welcher von beiden, sagt der Vertrag.
    'cancelPaidRefused' => 'Bezahlte Rechnung: Gutschrift statt Storno',
    'cancelUndatedRefused' => 'Rate ohne Eingangsdatum: erst „Datum nachtragen“',
    'cancelAmountlessUndoRefused' => 'Bezahlte Rate ohne Zahlbetrag: erst „Rückgängig“ wählen',
    'cancelAmountlessRefused' => 'Bezahlte Rate ohne Zahlbetrag lässt sich nicht stornieren',
    'cancelNotInvoiced' => 'Nur eine gestellte Rechnung lässt sich stornieren',
    'cancelledNotIssuable' => 'Stornierte Rate',
    'cancelledNotPayable' => 'Stornierte Rate: keine Zahlung möglich',
    'paymentChanged' => 'Zahlung wurde zwischenzeitlich geändert.',
    'invoicedRateNotTickable' => 'Rate bereits gestellt: Zahlung direkt an der Rechnung erfassen.',
    'alreadyInvoiced' => 'Rate schon gestellt',
    'alreadySentConfirm' => 'Schon versendet am :date. Erneut senden erst nach Bestätigung.',
    'noQuoteStages' => 'Kein angenommenes Angebot mit Raten',
    'undoRefused' => 'Zahlung lässt sich nicht zurücknehmen',
    'quoteItemNotChosen' => 'Diese Position wurde im Angebot nicht gewählt.',
    'quoteItemBilled' => 'Diese Position ist schon berechnet.',
    'quoteTimeBilled' => 'Der Zeitpreis ist schon berechnet.',
    'quoteTimeAfterRate' => 'Eine Rate ist schon gestellt. Die Zeit kann darin schon enthalten sein.',
    'quoteTimeTwice' => 'Der Zeitpreis steht schon auf dieser Rechnung.',
    'quoteTimeBesideRate' => 'Rate und Zeitpreis gehen nicht zusammen auf eine Rechnung. Die Zeit kann in der Rate schon enthalten sein.',
    'quoteHasRates' => 'Für dieses Angebot gibt es schon Raten.',
    'quoteNothingOpen' => 'Für dieses Angebot ist kein Betrag mehr offen.',
    'planSettled' => 'Der Zahlungsplan ist abgeschlossen.',
    'invoiceOnePlan' => 'Raten eines Zahlungsplans wählen',
    'newRateNeedsQuote' => 'Neue Raten legst du am Angebot über „Raten anlegen“ an.',
    'paidOn' => 'Bezahlt am',
    'paidAmountRequired' => 'Betrag muss größer als 0 € sein.',
    'tickUndated' => 'Ohne Eingangsdatum',
    'tickAmountless' => 'Ohne Zahlbetrag',
    'exportFailed' => 'Export abgebrochen bei Rechnung :number.',
    'paidRateKept' => 'Eine Rate mit erfasster Zahlung kannst du nicht entfernen oder zurücksetzen.',
    'sumDiffers' => 'Deine Raten ergeben :sum, der Gesamtbetrag ist :total.',
    'finalTakesNoPositions' => 'Endrechnung ohne weitere Positionen',
    'mixedQuotes' => 'Raten verschiedener Angebote gehen nur auf getrennte Rechnungen.',
    'finalNeedsOthers' => 'Die Schlussrechnung geht erst, wenn alle anderen Raten dieses Angebots berechnet sind. Noch offen: :rates. Stell sie zuerst oder nimm sie mit auf diese Rechnung.',
    'issuedBeforeLatest' => 'Frühestens :date',
    'dueBeforeIssued' => 'Frühestens am Rechnungsdatum',
    'invoice' => 'Rechnung',
    'previewNumber' => 'Entwurf',
    'invoice' => 'Rechnung',
    'pdfUnavailable' => 'PDF-Anhang nicht verfügbar',
    'invoiceStatus' => [
        'open' => 'Offen',
        'partial' => 'Teilzahlung',
        'overdue' => 'Überfällig',
        'paid' => 'Bezahlt',
        'cancelled' => 'Storniert',
    ],

    // #409: eine unbezahlte Rechnung wird storniert, nicht gutgeschrieben.
    'creditNoteNotPaid' => 'Nur eine bezahlte Rechnung lässt sich gutschreiben',
    'creditNoteTooLarge' => 'Höchstens :amount € gutschreibbar',
    'creditNoteNoStripePayment' => 'Keine Stripe-Zahlung zur Rückerstattung',

    // #418: die Gründe, die auf Storno und Gutschrift landen, wenn der Plan
    // als Ganzes abgewickelt wird.
    'settleAlreadySettled' => 'Der Zahlungsplan ist abgewickelt',
    'settleUndated' => 'Erst „Datum nachtragen“: :rates',
    'settleVoidReason' => 'Shooting abgesagt, Zahlungsplan abgewickelt',
    'settleCreditReason' => 'Shooting abgesagt, Anzahlung erstattet',

    // Hochgeladene Rechnungen und Dateien.
    'importQuickTitle' => 'Rechnung :number',
    'importNumberExists' => 'Die Rechnung :number gibt es schon.',
    'importDeleted' => 'Rechnung :number gelöscht',
    'importItemsDiffer' => 'Die Positionen ergeben :amount.',
    'importTaxLinesDiffer' => 'Netto und USt. ergeben :amount.',
    'importVatMismatch' => 'USt. passt nicht zum Steuersatz.',
    'importPaymentsTooHigh' => 'Höchstens :amount',
    'importTotalBelowCredits' => 'Mindestens :amount',
    'importHasCreditNote' => 'Zu dieser Rechnung gibt es eine Gutschrift.',
    'importCreditNoteNumberExists' => 'Die Gutschrift :number gibt es schon.',
    'importCreditNoteDeleted' => 'Gutschrift :number gelöscht',
    'importCreditNoteTooHigh' => 'Höchstens :amount',
    'importCreditNoteCancelled' => 'Die Rechnung ist storniert.',
    'fileTwice' => 'Diese Datei ist schon hochgeladen.',
    'fileExists' => 'Dieses Dokument hat bereits eine Datei.',
    'draftSaved' => 'Entwurf gespeichert.',

    // AURIC-326: eine fällige Rate ohne ausgestellte Rechnung.
    'invoiceMissing' => 'Rechnung fehlt',
    'issueInvoice' => 'Rechnung ausstellen',
    'invoiceMissingDue' => 'fällig am :date',
    'remindersAwaitInvoice' => 'Zahlungserinnerungen an Kunden laufen erst, wenn die Rechnung ausgestellt ist.',
];
