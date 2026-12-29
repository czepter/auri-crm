<?php

return [

    /*
    |--------------------------------------------------------------------------
    | G-06's three gates
    |--------------------------------------------------------------------------
    */

    'password_wrong' => 'Link oder Passwort stimmt nicht. Prüfe den Link aus der Mail.',
    'pin_wrong' => 'Dieser Code stimmt nicht.',

    'storage_unreachable' => 'Speicher nicht erreichbar. Später erneut versuchen.',
    'ingest_unreadable' => 'Diese Datei ist kein lesbares Bild. Lade sie neu exportiert noch einmal hoch.',
    'ingest_failed' => 'Verarbeitung fehlgeschlagen.',

    'email_link_sent' => 'Bestätigungslink verschickt — meist nach ein bis zwei Minuten da.',
    'email_throttled' => '{1} Zu viele Anfragen. Bitte in 1 Minute erneut versuchen.|[2,*] Zu viele Anfragen. Bitte in :minutes Minuten erneut versuchen.',

    // Uniform for expired, already used and never existed — the same reason
    // portal.link_dead makes no distinction either.
    'email_link_dead' => 'Dieser Bestätigungslink funktioniert nicht mehr.',

    // G-01 (#229): what a comment from somebody with no account is signed.
    'guest' => 'Gast',

    /*
    |--------------------------------------------------------------------------
    | Sets (C-19 media tab)
    |--------------------------------------------------------------------------
    */

    'last_set' => 'Eine Galerie braucht mindestens ein Set.',

    /*
    |--------------------------------------------------------------------------
    | Veröffentlichen
    |--------------------------------------------------------------------------
    */

    'empty_draft' => 'Die Galerie hat noch keine Bilder.',

    'copy_suffix' => 'Kopie',
    'home_redirect_required' => 'Pflichtfeld',
    'home_redirect_scheme' => 'Nur http- und https-Adressen',
    'home_redirect_self' => 'Zeigt auf :host selbst',
    'watermark_logo_raster_only' => 'Nur PNG oder WebP, kein SVG.',
    'favorites_task' => 'Auswahl bearbeiten: :title',
    'album_sent_task' => 'Album-Auswahl gesendet: :count Bilder',
    'prerelease_suffix' => 'Vorabversion',
    'deleted_note' => 'Galerie „:title“ gelöscht. Favoriten und Kommentare: :path',
    'deleted_note_untitled' => 'Galerie gelöscht. Favoriten und Kommentare: :path',

    'mail_password' => 'Passwort: :password',
    'published_subject' => 'Eure Galerie ist da',
    'album_reminder_subject' => 'Eure Albumauswahl: :title',
    'album_reminder_intro' => 'eure Galerie wartet noch auf eure Auswahl von :count Bildern fürs Album.',
    'album_reminder_deadline' => 'Die Frist dafür ist der :date.',

    'mail_sent' => 'E-Mail gesendet.',
    'published' => 'Galerie veröffentlicht.',
    'withdrawn' => 'Galerie zurückgenommen.',
    'access_saved' => 'Sichtbarkeit gespeichert.',
    'set_saved' => 'Set gespeichert',
    'set_name_required' => 'Gib dem Set einen Namen.',
    'set_description_max' => 'Höchstens 500 Zeichen.',
    'set_name_taken' => 'Ein Set mit diesem Namen gibt es schon.',

    /*
    |--------------------------------------------------------------------------
    | Pre-release
    |--------------------------------------------------------------------------
    */

    'prerelease_unavailable' => 'Pre-release ist nur vor der ersten Veröffentlichung möglich.',
    'preview_unavailable' => 'Externe Galerien haben keine Vorschau.',
    'prerelease_signup_refused' => 'Eintrag nicht möglich.',
];
