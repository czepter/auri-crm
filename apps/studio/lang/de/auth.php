<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | Deliberately uniform: "failed" never distinguishes an unknown address
    | from a wrong password, because the difference is what turns a login form
    | into an account-enumeration oracle.
    |
    */

    'failed' => 'Diese Zugangsdaten stimmen nicht mit unseren Daten überein.',

    // Uniform for an unknown address, an expired link and an already-accepted
    // one, for the same reason 'failed' is uniform.
    'invitation_invalid' => 'Diese Einladung ist nicht mehr gültig. Bitte im Studio nach einer neuen fragen.',

    // Said the same way whether or not the address has an account.
    'reset_sent' => 'Falls ein Konto zu dieser Adresse gehört, ist die E-Mail unterwegs.',
    'reset_done' => 'Passwort geändert. Jetzt anmelden.',
    'reset_done_passkeys' => 'Passwort geändert. Passkeys wurden gelöscht und müssen neu angelegt werden.',
    'password_changed' => 'Passwort geändert.',
    'password' => 'Das angegebene Passwort ist nicht korrekt.',
    'throttle' => 'Zu viele Anmeldeversuche. Bitte in :seconds Sekunden erneut versuchen.',
    'throttle_account' => 'Zu viele Anmeldeversuche. Bitte in :seconds Sekunden erneut versuchen, das Passwort zurücksetzen oder mit Passkey anmelden.',

    // Uniform for a wrong code, an expired one and a spent recovery code —
    // which of the three it was is not something to tell the browser.
    'mfa_invalid' => 'Dieser Code ist nicht gültig.',

    // One message for login and registration alike, so it says nothing about
    // which check failed.
    'passkey_failed' => 'Anmeldung mit Passkey fehlgeschlagen.',

    // Der Bestätigungslink aus der Profil-Mail — abgelaufen, verbraucht und
    // nie existiert sind dieselbe Antwort.
    'link_dead' => 'Dieser Link gilt nicht mehr. Bitte die Adresse erneut ändern.',
    'email_taken' => 'Diese Adresse wird inzwischen von einem anderen Zugang benutzt.',

    // Uniform for a wrong code, an expired one and one already used up on
    // attempts — which of those it was is not something to tell the browser.
    'email_verification_invalid' => 'Dieser Code ist nicht gültig.',
    'email_verification_link_dead' => 'Dieser Link gilt nicht mehr.',

];
