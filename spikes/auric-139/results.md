| # | Fall | erwartet | heute | Treffer heute | Prototyp | Treffer Prototyp |
|---|---|---|---|---|---|---|
| 01 | Antwort auf Studio-Nachricht, mit Zitat | A Hochzeit Lena | A Hochzeit Lena | ja | A Hochzeit Lena | ja |
| 02 | Antwort ohne Betreff | A Hochzeit Lena | A Hochzeit Lena | ja | A Hochzeit Lena | ja |
| 03 | Antwort nur als HTML | A Hochzeit Lena | Fehler, Mail verloren (Error: Class "App\Engagement\Support\PlainTextBody" not found) | **nein** | A Hochzeit Lena | ja |
| 04 | Adresse vom Provider in Großbuchstaben umgeschrieben | A Hochzeit Lena | A Hochzeit Lena | ja | A Hochzeit Lena | ja |
| 05 | Absender in anderer Schreibweise (Lena@Example.TEST) | A Hochzeit Lena | A Hochzeit Lena | ja | A Hochzeit Lena | ja |
| 06 | Zweiter Fall desselben Kontakts (Antwort in Fall B) | B Familienshooting Lena | B Familienshooting Lena | ja | B Familienshooting Lena | ja |
| 07 | Allen antworten, Fall-Adresse in To, weitere in Cc | A Hochzeit Lena | A Hochzeit Lena | ja | A Hochzeit Lena | ja |
| 08 | Zustellung doppelt (Provider-Replay, gleiche Message-ID) | A Hochzeit Lena | A Hochzeit Lena | ja | A Hochzeit Lena | ja |
| 09 | Antwort von zweiter Adresse der Kundin | triage | triage (sender_not_participant) | ja | triage | ja |
| 10 | Partner antwortet (Kontakt am Fall, nicht im Thread) | A Hochzeit Lena | triage (sender_not_participant) | **nein** | A Hochzeit Lena | ja |
| 11 | Plus-Adresse (lena+hochzeit@) | A Hochzeit Lena | triage (sender_not_participant) | **nein** | A Hochzeit Lena | ja |
| 12 | Fremder Kontakt schreibt an Fall-Adresse | triage | triage (sender_not_participant) | ja | triage | ja |
| 13 | Abwesenheitsnotiz (Auto-Submitted) | ignoriert | A Hochzeit Lena | **nein** | ignoriert | ja |
| 14 | Abwesenheitsnotiz ohne Auto-Submitted, mit X-Autoreply | ignoriert | A Hochzeit Lena | **nein** | ignoriert | ja |
| 15 | Unzustellbar-Meldung (mailer-daemon) | ignoriert | triage (sender_not_participant) | ja | ignoriert | ja |
| 16 | Absenderdomain ohne DMARC-Policy (dmarc=none) | A Hochzeit Lena | triage (dmarc_unverified) | **nein** | A Hochzeit Lena | ja |
| 17 | MX schreibt keinen Authentication-Results-Header | A Hochzeit Lena | triage (dmarc_unverified) | **nein** | A Hochzeit Lena | ja |
| 18 | DMARC fail (gefälschter Absender) | triage | quarantined (dmarc_fail) | ja | triage | ja |
| 19 | Catch-all-Postfach setzt Delivered-To aufs Postfach, Fall-Adresse in X-Original-To | A Hochzeit Lena | abgewiesen | **nein** | A Hochzeit Lena | ja |
| 20 | Weitergeleitet an Catch-all (Fwd, neue Message-ID) | A Hochzeit Lena | triage (catch_all) | **nein** | triage | **nein** |
| 21 | Neue Mail an Catch-all, Kontakt mit genau einem Fall | D Hochzeit Jana | triage (catch_all) | **nein** | D Hochzeit Jana | ja |
| 22 | Neue Mail an Catch-all, Kontakt mit zwei Fällen | triage | triage (catch_all) | ja | triage | ja |
| 23 | Antwort auf Angebots-/Automationsmail, Reply-To = Catch-all, In-Reply-To unbekannt | D Hochzeit Jana | triage (catch_all) | **nein** | D Hochzeit Jana | ja |
| 24 | Antwort auf Angebotsmail, Reply-To = eigenes Studiopostfach | D Hochzeit Jana | abgewiesen | **nein** | abgewiesen | **nein** |
| 25 | Alte Mail nach Secret-Rotation beantwortet | D Hochzeit Jana | abgewiesen | **nein** | abgewiesen | **nein** |
| 26 | Antwort im Thread ohne Fall | triage | Thread ohne Fall | ja | triage | ja |

Treffer heute: 13/26 (50 %). Treffer Prototyp: 23/26 (88 %).
