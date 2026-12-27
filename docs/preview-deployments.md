# Preview-Deployments

`docker-compose.coolify.preview.yml` startet einen Branch oder Pull Request
als eigenen Stack auf Coolify. Der Server baut nichts: Beide Images kommen
aus GHCR, gebaut von `.github/workflows/release-image.yml`, getaggt mit dem
Commit, den Coolify deployt. Jeder dauerhaft laufende Service hat `mem_limit`
und `cpus`, zusammen höchstens 5 GB RAM.

Unterschiede zu Prod, sonst ist die Datei identisch:

| | Prod | Preview |
|---|---|---|
| Studio-Image | `ghcr.io/.../studio:${VERSION}` | `ghcr.io/.../studio:sha-${SOURCE_COMMIT}` |
| Gallery | `ghcr.io/.../gallery:${VERSION}` | `ghcr.io/.../gallery:sha-${SOURCE_COMMIT}` |
| Limits | nur `horizon` und `gotenberg` | jeder dauerhaft laufende Service |
| Mail | `MAIL_URL` | fest `smtp://mailpit:1025`, nicht überschreibbar; Mailpit als eigener Service mit Domain und Login |
| IMAP-Abruf | `MAIL_INBOUND_IMAP_*` | entfernt; `mail:poll-inbound` meldet dann „nichts zu tun“ |
| Sentry | `STUDIO_SENTRY_DSN`, `GALLERY_SENTRY_DSN` | Default leer, das SDK bleibt inaktiv |
| Key-Value-Store | `redis:8-alpine` | `valkey/valkey:9-alpine`, siehe unten |

Ein Preview hat eigenes Postgres, Valkey, RustFS und Mailpit in eigenen Named
Volumes. Es sieht keine Prod-Daten und verschickt keine echten Mails.

## Deployen

1. In GitHub unter Actions den Workflow „Release images“ mit „Run workflow“
   auf dem Branch starten, den Coolify deployt (`dev`).
2. Warten, bis der Lauf grün ist. Er pusht beide Images als
   `sha-<voller Commit>` und `<branch>`; `latest` und Versions-Tags bleiben
   unverändert.
3. In Coolify deployen.

Ist der Branch seit dem Lauf weitergewandert, gibt es für den neuen Commit
kein Image. Der Deploy scheitert dann beim Pull, ohne auf einen Build
auszuweichen. Workflow erneut starten, dann deployen. Ein Push auf `dev`
löst über die Watch Paths weiterhin einen Deploy aus, der aus demselben
Grund scheitert.

Der Coolify-Server braucht Leserechte auf `ghcr.io/czepter/auri-crm/*`:
ein `docker login ghcr.io` mit einem Token, das `read:packages` hat. Der
Token steht nie im Repo. Ohne Login antwortet GHCR auf den Pull mit `denied`.

`APP_VERSION` im Image ist der Branch (`dev`), `SENTRY_RELEASE` der Commit.

## Demo-Daten

Mit `DEMO_SEED=true` in den Variablen der Resource füllt `demo-seed` beim
ersten Deploy eine leere Datenbank mit Anfragen, Projekten, Angeboten,
Rechnungen und Galerien. Ohne die Variable endet er sofort, die Datenbank
bleibt leer und `/einrichtung` auf der Admin-Domain legt den ersten Owner
an. Läuft er erneut und findet einen Benutzer, endet er ohne Änderung. Schlägt er fehl, starten `api`,
`portal` und `admin` nicht. `horizon` und `scheduler` warten auf ihn, damit
die Jobs aus dem Lauf erst nach dem Commit ankommen.

## Zugangsdaten

Mit Demo-Daten:

| Dienst | Benutzer | Passwort |
|---|---|---|
| Admin | `christian@nordlicht.test` (Owner), `nina@nordlicht.test` | `password` |
| Galerie „Hochzeit Merle und Ole“ | | `demo` |

Login für die Mailpit-Oberfläche: Benutzer und Passwort stehen in Coolify
als `SERVICE_USER_MAILPIT` und `SERVICE_PASSWORD_MAILPIT`. SMTP auf Port
1025 bleibt ohne Login, die App verschickt ohne Zugangsdaten.

Postgres, Valkey und RustFS bleiben bei den von Coolify erzeugten Werten.
Postgres übernimmt Benutzer und Passwort nur beim Anlegen des Volumes; feste
Werte in der Datei sperren jede bestehende Resource aus.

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

`SOURCE_COMMIT` liefert Coolify. Fehlt es, heißt der Tag `sha-` und der
Pull scheitert.

Die Magic Variables (`SERVICE_FQDN_*`, `SERVICE_URL_*`, `SERVICE_USER_*`,
`SERVICE_PASSWORD_*`, `SERVICE_REALBASE64_*`) stehen genau wie in Prod und
werden von Coolify je Resource erzeugt. Nicht von Hand setzen, nicht in der
Datei ändern; `docker/app/check-coolify-compose.php` prüft die Regeln dazu
auch für diese Datei:

```sh
php docker/app/check-coolify-compose.php --preview docker-compose.coolify.preview.yml
```

`--preview` lässt die Prüfung zusätzlich an jedem `build:` und an jedem
dauerhaft laufenden Service ohne `mem_limit` oder `cpus` scheitern.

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

Ein geschlossener PR sollte sein Preview mitnehmen. Gezogene Images bleiben
pro Commit-Tag auf dem Server liegen, bis Coolifys Docker Cleanup sie
entfernt. In GHCR bleiben die `sha-*`-Tags ebenfalls liegen.

## Ungeprüft

- Ob Coolify bei einer Compose-Application je PR für alle sechs Services
  eigene Preview-Domains sauber vergibt und die `SERVICE_FQDN_*`-Werte
  entsprechend setzt.
- Ob Coolify `SOURCE_COMMIT` bei Compose-Deploys schon beim Interpolieren
  der Datei als vollen Commit setzt oder nur mit „Include Source Commit in
  Build“. Ohne den vollen Commit passt kein Tag.
- Ob Coolify bei einem gescheiterten Pull die laufenden Container stehen
  lässt.
- Ob beim Schließen eines PRs auch die Volumes des Previews gelöscht werden.
- Die Limits außer `horizon` (1 GB) und `gotenberg` (640 MB) sind geschätzt,
  nicht gemessen. Ein Container über `mem_limit` wird vom Kernel beendet und
  von `restart: unless-stopped` neu gestartet.
- Previews für PRs aus Forks: der Workflow läuft nur im Repo, für ihren
  Commit gibt es kein Image.
- Valkey warnt beim Start, wenn `vm.overcommit_memory` auf dem Host nicht 1
  ist; Hintergrund-Saves können dann fehlschlagen. Stand auf dem
  Coolify-Server unbekannt, Redis in Prod betrifft es genauso.
