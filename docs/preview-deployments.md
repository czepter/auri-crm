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
| Mail | `MAIL_URL` | fest `smtp://mailpit:1025`, nicht überschreibbar; Mailpit als eigener Service mit Domain und Login |
| IMAP-Abruf | `MAIL_INBOUND_IMAP_*` | entfernt; `mail:poll-inbound` meldet dann „nichts zu tun“ |
| Sentry | `STUDIO_SENTRY_DSN`, `GALLERY_SENTRY_DSN` | Default leer, das SDK bleibt inaktiv |
| Key-Value-Store | `redis:8-alpine` | `valkey/valkey:9-alpine`, siehe unten |
| Zugangsdaten | von Coolify erzeugt | fest in der Datei, siehe unten |

Ein Preview hat eigenes Postgres, Valkey, RustFS und Mailpit in eigenen Named
Volumes. Es sieht keine Prod-Daten und verschickt keine echten Mails.

## Demo-Daten

Mit `DEMO_SEED=true` in den Variablen der Resource füllt `demo-seed` beim
ersten Deploy eine leere Datenbank mit Anfragen, Projekten, Angeboten,
Rechnungen und Galerien. Ohne die Variable endet er sofort, die Datenbank
bleibt leer und `/einrichtung` auf der Admin-Domain legt den ersten Owner
an. Läuft er erneut und findet einen Benutzer, endet er ohne Änderung. Schlägt er fehl, starten `api`,
`portal` und `admin` nicht. `horizon` und `scheduler` warten auf ihn, damit
die Jobs aus dem Lauf erst nach dem Commit ankommen.

## Zugangsdaten

Jedes Preview hat dieselben festen Zugangsdaten:

| Dienst | Benutzer | Passwort |
|---|---|---|
| Admin (mit Demo-Daten) | `christian@nordlicht.test` (Owner), `nina@nordlicht.test` | `password` |
| Galerie „Hochzeit Merle und Ole“ | | `demo` |
| Mailpit-Oberfläche | `mailpit` | `password` |
| RustFS | `studio` | `studio-media-secret` |
| Postgres | `studio` | `studio` |
| Valkey | | `studio` |

SMTP auf Port 1025 hat keinen Login. `APP_KEY` und die Mercure-Schlüssel
erzeugt Coolify weiter je Resource.

Postgres übernimmt Benutzer und Passwort nur beim Anlegen des Volumes. Eine
Resource, die vorher mit erzeugten Werten lief, braucht neue Volumes.

Lokal:

```sh
docker compose run --rm -e APP_SURFACE=admin -e DEMO_SEED=true -e REDIS_CLIENT=predis php php artisan db:seed --class=DemoContentSeeder --force
```

## In Coolify anlegen

1. Neue Resource, Quelle ist das GitHub-Repo über die GitHub App.
2. Build Pack **Docker Compose**, Base Directory `/`, Docker Compose
   Location `/docker-compose.coolify.preview.yml`.
3. Branch `dev` für ein dauerhaftes Preview, oder Preview Deployments für
   Pull Requests einschalten.
4. Domains für `admin`, `portal`, `api`, `gallery`, `rustfs` und `mailpit`
   prüfen. Jede braucht den internen Port: admin, portal und api `:8080`,
   gallery `:4321`, rustfs `:9000`, mailpit `:8025`. Bei `admin` fehlt er
   nach dem Anlegen, weil `api` die Admin-Domain vorher ohne Port nennt.
5. Variablen unten setzen, deployen.

## Variablen

Von Hand zu setzen, Werte stehen nie im Repo:

| Variable | |
|---|---|
| `MAIL_FROM_ADDRESS` | Absender der Mails, die in Mailpit landen |

Optional: `STRIPE_WEBHOOK_SECRET` (leer lehnt `/stripe/webhook` jede
Anfrage ab), `MAIL_FROM_NAME`,
`DEMO_SEED`, `MAIL_SUPPORT_ADDRESS`, `MAIL_INBOUND_DOMAIN`, `MAIL_INBOUND_AUTHSERV_ID`,
`MAIL_INBOUND_SIGNING_SECRET`, `MAIL_INBOUND_MAX_BYTES`, `RELEASE_LOG_URL`,
`POSTGRES_DB`, `AWS_BUCKET`. Die beiden Sentry-DSNs bleiben leer, damit
Fehler aus Previews nicht in den Prod-Projekten landen.

`MAIL_URL` ist absichtlich keine Variable. Ein Preview oder eine Demo
verschickt nie an echte Adressen, auch nicht nach einer Änderung in Coolify.
Steht `MAIL_URL` aus einer älteren Version noch in den Variablen der
Resource, wirkt es nicht mehr und kann gelöscht werden.

`SOURCE_COMMIT` liefert Coolify. Fehlt es, heißen die Images `...:local`
und `APP_VERSION` ist `preview-local`.

Die übrigen Magic Variables (`SERVICE_FQDN_*`, `SERVICE_URL_*`,
`SERVICE_PASSWORD_64_*`, `SERVICE_REALBASE64_*`) stehen genau wie in Prod und
werden von Coolify je Resource erzeugt. Nicht von Hand setzen, nicht in der
Datei ändern; `docker/app/check-coolify-compose.php` prüft die Regeln dazu
auch für diese Datei:

```sh
php docker/app/check-coolify-compose.php docker-compose.coolify.preview.yml
```

## Valkey statt Redis

Valkey steht unter BSD-Lizenz, wird von einer Foundation statt einem
einzelnen Hersteller getragen und spricht dasselbe Protokoll (RESP). Das
passt zum Self-hosted-Prinzip des Stacks. Die App merkt davon nichts: Der Service heißt weiter `redis`,
`REDIS_*` und `REDIS_CLIENT=predis` bleiben, Code ändert sich nicht.

Prod läuft noch auf `redis:8-alpine`. Das Preview weicht damit bewusst ab
und dient als Canary für einen späteren Wechsel in Prod. Persistenz wie
bisher mit `--appendonly yes`, Daten unter `/data` im Volume `redisdata`.

Prod wechselt mit leerem Volume, Redis-Daten werden nicht übernommen.
Vorher zu prüfen:

- Horizon und Queues: Lua-Skripte, Blocking Pops, `horizon:status`, Retry
  und Failed Jobs.
- Cache und Locks: `migrate --isolated` nutzt einen Cache-Lock,
  `withoutOverlapping` im Scheduler ebenso.
- Sessions liegen in der Datenbank (`SESSION_DRIVER=database`) und sind
  nicht betroffen.

Getestet ist nur ein isolierter Container: `valkey-cli ping` mit Passwort
liefert `PONG`, ohne Passwort `NOAUTH`, `appendonly` ist aktiv und schreibt
nach `/data/appendonlydir`. Die App gegen Valkey ist ungeprüft.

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
- Ein Build mit beiden Images auf dem Server ist nicht gemessen; RAM und
  Dauer auf dem VPS sind offen.
- Valkey warnt beim Start, wenn `vm.overcommit_memory` auf dem Host nicht 1
  ist; Hintergrund-Saves können dann fehlschlagen. Stand auf dem
  Coolify-Server unbekannt, Redis in Prod betrifft es genauso.
