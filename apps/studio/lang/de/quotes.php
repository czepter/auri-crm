<?php

return [
    // Steht am Namensfeld, weil das Formular kein zweites Feld hat.
    'emptyPackage' => 'Angebot ohne Positionen',
    'noPrimaryContact' => 'Kein Hauptkontakt',
    'notOpen' => 'Angebot ist nicht mehr offen',
    'validityChanged' => 'Gültigkeit wurde zwischenzeitlich geändert',
    'validUntilMustBeLater' => 'Datum muss nach dem bisherigen liegen',
    'revoke' => [
        'notAccepted' => 'Angebot ist nicht angenommen',
        'byClient' => 'Annahme bleibt: Sie kommt nicht vom Studio',
        'noSnapshot' => 'Annahme bleibt: Stand davor fehlt',
        'draft' => 'Annahme bleibt: Rechnungsentwurf vorhanden',
        'invoiced' => 'Annahme bleibt: Rechnung ist ausgestellt',
        'paid' => 'Annahme bleibt: Zahlung ist erfasst',
        'planForeign' => 'Annahme bleibt: Zahlungsplan stammt nicht aus dieser Buchung',
        'planChanged' => 'Annahme bleibt: Zahlungsplan wurde geändert',
    ],
    'negativeNet' => 'Gesamtbetrag unter 0 €',
    'sentVia' => ['mail' => 'per E-Mail', 'self' => 'selbst geschickt'],
    // Zeigt auf den Abschnitt, in dem die Quelle hinterlegt wird.
    'stagePercentSum' => 'Die Zahlungsstufen ergeben :percent %, nicht 100 %.',
    'widerrufMissing' => 'Widerrufsbelehrung fehlt — unter Einstellungen · Impressum & AGB hinterlegen',

    'clientMailOff' => 'E-Mails an Kunden sind ausgeschaltet.',
    'noQuoteLink' => ':name hat keinen Portal-Zugang mehr. Angebot herunterladen, selbst schicken und als gesendet markieren.',
    'noFollowUpLink' => ':name hat keinen Portal-Zugang mehr. Angebot herunterladen und selbst schicken.',

    // Hochgeladene Angebote.
    'importNumberExists' => 'Das Angebot :number gibt es schon.',
    'importDeleted' => 'Angebot :number gelöscht',
    'importQuickTitle' => 'Angebot :number',

    'sent' => 'Angebot gesendet.',
    'followed_up' => 'Nachfassen gesendet.',
];
