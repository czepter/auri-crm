# Preview-Deployments

`docker-compose.coolify.preview.yml` startet einen Branch oder Pull Request
als eigenen Stack auf Coolify. Anders als `docker-compose.coolify.yml` baut
die Datei beide Images auf dem Coolify-Server aus dem ausgecheckten Stand,
statt einen Release-Tag aus GHCR zu ziehen. Damit läuft jeder Commit, ohne
dass vorher ein Release oder ein `workflow_dispatch` nötig ist.

Unterschiede zu Prod, sonst ist die Datei identisch:

| | Prod | Preview |
|---|---|---|
| Studio-Image | `ghcr.io/.../studio:${VERSION}` | gebaut von `admin` (`docker/app/Dockerfile`, Stage `app`), Tag `auri-studio-preview:${SOURCE_COMMIT}` |
| Übrige Studio-Services | dasselbe GHCR-Image | dasselbe lokale Tag, `pull_policy: never`, kein eigener Build |
| Gallery | `ghcr.io/.../gallery:${VERSION}` | gebaut aus `docker/gallery/Dockerfile`, Stage `gallery` |
| Mail | `MAIL_URL` | Default `smtp://mailpit:1025`, Mailpit als eigener Service mit Domain |
| IMAP-Abruf | `MAIL_INBOUND_IMAP_*` | entfernt; `mail:poll-inbound` meldet dann „nichts zu tun“ |
| Sentry | `STUDIO_SENTRY_DSN`, `GALLERY_SENTRY_DSN` | Default leer, das SDK bleibt inaktiv |

Ein Preview hat eigenes Postgres, Redis, RustFS und Mailpit in eigenen Named
Volumes. Es sieht keine Prod-Daten und verschickt keine echten Mails. Nach
dem Start ist die Datenbank leer; `/einrichtung` auf der Admin-Domain legt
den ersten Owner an.

## In Coolify anlegen

1. Neue Resource, Quelle ist das GitHub-Repo über die GitHub App.
2. Build Pack **Docker Compose**, Base Directory `/`, Docker Compose
   Location `/docker-compose.coolify.preview.yml`.
3. Branch `dev` für ein dauerhaftes Preview, oder Preview Deployments für
   Pull Requests einschalten.
4. Domains für `admin`, `portal`, `api`, `gallery`, `rustfs` und `mailpit`
   vergeben.
5. Variablen unten setzen, deployen.

## Variablen

Von Hand zu setzen, Werte stehen nie im Repo:

| Variable | |
|---|---|
| `STRIPE_WEBHOOK_SECRET` | Pflicht, sonst bricht `docker compose` ab. Ein Platzhalter genügt, solange kein Stripe-Testkonto angebunden ist |
| `MAIL_FROM_ADDRESS` | Absender der Mails, die in Mailpit landen |

Optional: `MAIL_URL` (nur um Mailpit zu ersetzen), `MAIL_FROM_NAME`,
`MAIL_SUPPORT_ADDRESS`, `MAIL_INBOUND_DOMAIN`, `MAIL_INBOUND_AUTHSERV_ID`,
`MAIL_INBOUND_SIGNING_SECRET`, `MAIL_INBOUND_MAX_BYTES`, `RELEASE_LOG_URL`,
`POSTGRES_DB`, `AWS_BUCKET`. Die beiden Sentry-DSNs bleiben leer, damit
Fehler aus Previews nicht in den Prod-Projekten landen.

`SOURCE_COMMIT` liefert Coolify. Fehlt es, heißen die Images `...:local`
und `APP_VERSION` ist `preview-local`.

Die Magic Variables (`SERVICE_FQDN_*`, `SERVICE_URL_*`, `SERVICE_USER_*`,
`SERVICE_PASSWORD_*`, `SERVICE_REALBASE64_*`) stehen genau wie in Prod und
werden von Coolify je Resource erzeugt. Nicht von Hand setzen, nicht in der
Datei ändern; `docker/app/check-coolify-compose.php` prüft die Regeln dazu
auch für diese Datei:

```sh
php docker/app/check-coolify-compose.php docker-compose.coolify.preview.yml
```

## Aufräumen

Ein geschlossener PR sollte sein Preview mitnehmen. Gebaute Images bleiben
pro Commit-Tag auf dem Server liegen, bis Coolifys Docker Cleanup sie
entfernt.

## Ungeprüft

- Ob Coolify bei einer Compose-Application je PR für alle sechs Services
  eigene Preview-Domains sauber vergibt und die `SERVICE_FQDN_*`-Werte
  entsprechend setzt.
- Ob Coolify `SOURCE_COMMIT` bei Compose-Builds schon beim Interpolieren der
  Datei setzt oder nur mit „Include Source Commit in Build“.
- Ob Coolify vor `up` ein `docker compose pull` ausführt und dabei an den
  lokalen Tags scheitert. Compose selbst baut vor dem Start und überspringt
  `pull_policy: never`.
- Ob beim Schließen eines PRs auch die Volumes des Previews gelöscht werden.
- Mailpit hat eine öffentliche Domain ohne Login. Wer die URL kennt, liest
  die Preview-Mails.
- Ein Build mit beiden Images auf dem Server ist nicht gemessen; RAM und
  Dauer auf dem VPS sind offen.
