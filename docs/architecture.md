# Architecture

One Laravel application and one Astro application, in one repository,
deployed as several containers from two images. This document covers the
seams that cut across every feature — the surfaces, the module layout, the
layered authorization, the shared data conventions and the generated
artifacts. Everything vertical (queues, media, documents, imports) has its
own document; see the index at the end.

## Surfaces

A **surface** is a deployment of the Laravel application serving exactly one
audience. `APP_SURFACE` selects one route file at boot and no other is ever
registered:

```php
// App\Support\Surface::registerRoutes(), called from bootstrap/app.php
match ($surface) {
    self::API => Route::middleware('api')->prefix('api')->group($file),
    default   => Route::middleware('web')->group($file),
};
```

| Surface | Route file | Guard | Session cookie | Authenticated by |
|---|---|---|---|---|
| `admin` | `routes/admin.php` | `staff` | `studio_admin_session` | Password, plus opt-in TOTP for whoever has enrolled |
| `portal` | `routes/portal.php` | `portal` | `studio_portal_session` | Single-use magic link, 15 minutes |
| `api` | `routes/api.php` | `api` | — (bearer only) | Sanctum token on a Contact, an `ApiToken`, or a staff OAuth token |

Three consequences worth stating plainly, because they are the reason the
model exists:

1. **Absence, not middleware.** The admin routes are not merely guarded on
   the portal container — no controller is registered for them there. A
   misconfigured middleware cannot expose what was never routed. The same
   rule is why Horizon's auto-discovery is disabled in `composer.json` and
   its providers are registered by hand in `bootstrap/providers.php`, admin
   surface only.
2. **An unknown surface throws at boot**, not on the first request.
3. **Separate cookies per surface** (`Surface::COOKIES`). A `Contact` is not
   a `User` and must never become one; two audiences sharing a cookie name on
   one host is how one becomes the other, even if the guard would eventually
   refuse.

`SurfaceIsolationTest` and `AudienceMatrixTest` hold this: every route group
is asserted against every audience, so an unguarded route is a test failure
rather than an omission. Deliberate exceptions live in the matrix's own
`PUBLIC_ROUTES` list — the portal login, the calendar subscription feed, the
Stripe webhook — so each is a recorded decision.

The Astro gallery (`apps/gallery`) is the fourth audience and not a surface
at all: its own image, its own process, reaching Laravel only over the api
surface's public JSON. It is server-rendered rather than prerendered because
which gallery version is current changes the moment a studio owner
republishes.

(A marketing site exists at [czepter/auri-crm-site](https://github.com/czepter/auri-crm-site) —
not a surface, since it has neither authentication nor a Laravel dependency.)

## Authorization, in four layers

Each layer answers a different question, and each runs earlier than the one
below it:

| Layer | Question | Where |
|---|---|---|
| Surface | Does this route exist in this process at all? | `config/surface.php` |
| Audience | Was this request authenticated by the guard this route expects? | `EnsureAudience` (`audience:staff\|portal\|api`) |
| Capability / scope | Is this action switched on, and was this token granted it? | `EnsurePortalCapability`, `EnsureApiTokenScope` |
| Policy | May *this* principal touch *this* record? | `app/Policies` |

Policies run too late to be a first line of defence — by then the request has
already been routed and the principal resolved — which is why the three
layers above them exist.

Other middleware in the global and per-route stacks:

| Middleware | Does |
|---|---|
| `AssignRequestId` | Mints/echoes `X-Request-Id`, prepended globally on all three surfaces |
| `EnsureNoStaffExists` | Gates `/einrichtung`: 404s the moment any staff user exists, same as a route that was never registered |
| `RequireStudioOnboarding` | Redirects GET requests to `/einrichtung/studio` until the studio's first-run settings wizard is completed |
| `EnsureIdempotentWrite` | Every api write route: claims an idempotency row *before* the route runs, replays the cached response |
| `EnsurePortalMaintenanceClosure` | Wraps the whole portal; the logo and the Impressum stay reachable from the closure screen |
| `EnsureGalleryGate` | Declares which of a gallery's gates (password, download PIN) a route needs already satisfied |
| `HandleInertiaRequests` | Per-surface root view, so each surface loads its own Vite entrypoint and theme |

`EnsurePortalCapability` refuses with **404, never 403** — a capability the
studio has switched off should look like a feature that does not exist. The
hidden button in the Vue component is the affordance half of the same rule.

## Glossary

| Term | Meaning |
|---|---|
| Case | `ClientCase`: the record of one job for a client, from first inquiry to delivery. |
| Lead | The sales facet of a case: source, stage, reminders, inquiry text. |
| Shoot | One appointment on a case; a case has one or several. |
| Projekt | What the UI calls a booked case. |

Inquiry and project are one case in two phases. Class names say `Case`;
`Project` survives only in the type and field names (`ProjectType`,
`ProjectField`) and in route, page and translation names.

## Domain modules

`apps/studio/app` is organised by domain, not by Laravel artifact type. There
is no top-level `app/Actions` or `app/Jobs` holding everything; each module
owns its own:

```
app/Crm/
  Actions/  Data/  Enums/  Events/  Http/  Listeners/  Models/  Support/
```

| # | Module | Owns |
|---|---|---|
| 1 | `Numbering` | Document number ranges and allocation |
| 2 | `Documents` | Templates, merge fields, the shared vocabulary behind all three document types |
| 3 | `Media` | Ingest, multipart upload, derivatives, ZIP builds |
| 4 | `Crm` | Cases, leads, contacts, shoots, the board, tasks, forms, timeline |
| 5 | `Catalog` | Packages and priced items |
| 6 | `Engagement` | Message threads between studio and client |
| 7 | `Portal` | The client surface's own screens and notifications |
| 8 | `Quotes` | Quote building, sending, acceptance |
| 9 | `Contracts` | Contracts, signers, signatures, clause catalog |
| 10 | `Payments` | Payment plans, installments, Stripe |
| 11 | `Gallery` | Galleries, versions, gates, favorites, comments, delivery |
| 12 | `Automation` | Versioned graph workflows, event triggers, wait nodes, runs and drafts |
| 13 | `Settings` | Studio profile, portal capabilities, document settings |
| 14 | `Reporting` | Revenue, funnel, cash-flow and shoot reports |
| 15 | `Privacy` | Studio export and deletion, DSGVO requests, retention |
| 16 | `Integration` | The public integration API, API tokens |
| 17 | `Help` | Help articles |
| 18 | `Releases` | The release log |
| 19 | `Staff` | Staff notifications, digests, onboarding reminders |

`tests/Arch/LayeringTest.php` holds this list. A module may use the kernel
(`Concerns`, `Support`, `Enums`, `Models`, `Data`, `Jobs`, `Notifications`)
and the modules above it; never one below. `Http`, `Console`, `Mcp` and
`Screens` inside any module are consumer code: they may use anything, nothing
may use them. The top-level `Http`, `Policies`, `Providers`, `Templates` and
`Migration` wire modules together and sit outside the order.

Only genuinely cross-cutting things stay at the top level: `Http/Middleware`,
`Concerns`, `Support`, `Providers`, `Policies`, `Enums`, `Data`, `Jobs`,
`Notifications`, and the models in `app/Models` that belong to no single
module (`User`, `UserEmailChange`, `UserEmailVerification`, `StaffInvitation`,
`Absence`, `StudioSettings`, `StudioClosure`, `AuditLog`, `RecentView`,
`WorkflowEvent`).

Console commands live beside their module too, which is why
`bootstrap/app.php` names each one explicitly in `withCommands()` — nothing
in `app/Console/Commands` is auto-discovered, because that directory is not
used.

Which actor drives which of these modules is drawn in
[anwendungsfalldiagramm.svg](anwendungsfalldiagramm.svg); the notification
fan-out behind it — who is notified, which of the three transports carries
it, and where preferences, quiet hours and the digest sit — has its own
diagram in
[benachrichtigungen-anwendungsfaelle.svg](benachrichtigungen-anwendungsfaelle.svg).
Both are generated from the `.puml` files beside them:

```
docker run --rm -v "$PWD/docs":/data -w /data plantuml/plantuml -tsvg \
  anwendungsfalldiagramm.puml benachrichtigungen-anwendungsfaelle.puml
```

## Data conventions

**Split identity** (`App\Concerns\HasPublicId`). The bigint primary key stays
inside the database, carrying foreign keys and joins. A CUID2 in `public_id`
is the only identifier that ever leaves the server, and it is the route key.
The trait also adds `id` to `$hidden`. `NoInternalIdsTest` and `PublicIdTest`
assert that no internal id reaches a response payload.

**Dormant tenancy** (`App\Concerns\BelongsToTenant`). Every tenant-owned
model gets a global `where tenant_id = config('tenancy.tenant_id')` scope and
has `tenant_id` filled on create. Each deployment runs a single studio per
stack: `tenant_id` columns and `BelongsToTenant` hold the schema seam, while
multi-tenant runtime isolation (queues, permissions, validation, caches) is
deliberately inactive. `TenantSeamTest` holds both the scope and model
coverage.

**Append-only audit log** (`App\Models\AuditLog`). `UPDATED_AT` is null and
`updating` throws. The application-level guarantee is backed by DB-level
privilege revocation — see [studio/docs/database-grants.md](../apps/studio/docs/database-grants.md).

## Async and storage

Everything slow is a queued job on a named queue, supervised by Horizon:
`default`, `mail`, `render`, `media.ingest`, `media.zip`, each with its own
timeout in `config/horizon.php`. Scheduled commands in `bootstrap/app.php`
run from a dedicated `scheduler` container in a deployment, covering the
multipart-upload reaper, inbound mailbox polling, Telegram bundles, and the
graph workflow engine (waking due wait nodes, recovering leased runs,
starting yearly and studio workflows, and draining the workflow event outbox,
replacing the retired `AutomationRule` date-offset sweep). See
[studio/docs/queue.md](../apps/studio/docs/queue.md).

Object storage sits behind two Flysystem S3 disks ([ADR-0002](adr/0002-getrennte-speicherbereiche.md)):
`media` (gallery originals, derivatives, ZIP builds, studio exports) and
`documents` (invoices, credit notes, contracts, imported originals,
questionnaire files, branding, catalog images) in separate buckets so
documents and multi-gigabyte galleries have independent volumes and backup
boundaries. Nothing in `app/` names a storage vendor; only the Compose files'
environment variables do, keeping self-hosted RustFS and hosted S3-compatible
buckets interchangeable. See
[studio/docs/media.md](../apps/studio/docs/media.md).

PDF rendering is Gotenberg over HTTP, called only from the `render` queue,
never from a request thread.

## Observability

`X-Request-Id` is minted at the edge if the caller did not send one, echoed
on the response, pushed into the log context, and — via
`ObservabilityServiceProvider` — stamped onto every queued job's payload as
it is pushed. The Astro gallery forwards the same header into its api calls
(`apps/gallery/src/lib/observability/`), so one id follows a guest's page
view through SSR, into Laravel, and out into a job.

Errors go to a self-hosted GlitchTip over the Sentry protocol — our own
infrastructure rather than a hosted processor, which is one fewer DSGVO
processor rather than one more. The SDK is fully inert until
`SENTRY_LARAVEL_DSN` is set, so a local stack sends nothing by default.
`SENTRY_RELEASE` is baked into the image from the git SHA at build time, so
an error is attributable to the deploy that shipped it.

## Generated artifacts

Two files are generated from the PHP source, committed, and diffed in CI. A
stale one fails the build:

| File | Generated by | Consumed by |
|---|---|---|
| `apps/studio/resources/js/types/generated.d.ts` | `php artisan typescript:transform` (from `spatie/laravel-data` objects) | The Vue components' Inertia props |
| `packages/contracts/openapi.json` | `php artisan scramble:export`, under `APP_SURFACE=api` | Integrations reading the api surface's contract |

A contract nothing regenerates is a contract nobody can trust, which is why
both are drift-checked rather than merely produced once.

## MCP

`App\Integration\Mcp` is an MCP server (laravel/mcp) mounted on the api
surface by `routes/mcp.php` — streamable HTTP at `/mcp` for a remote client
such as claude.ai, stdio for one that spawns the app itself
(`APP_SURFACE=api php artisan mcp:start studio`).

Its tools hold no logic. Each one names a route in `routes/api.php` and is
answered by it, through this app's own HTTP kernel (`ApiCall`) carrying the
bearer that opened the session — so `audience:api`, `scope:` and `idempotent`
run on a tool call exactly as they do on an outside integration's, and the
audit log stays complete. `ToolDefinition` is what differs between one and
the next: the name and description an assistant reads, the input schema, and
which route it stands for.

The bearer is a staff member's own OAuth token (the authorization server is
the admin surface: `/oauth/authorize`, `/oauth/token`, `/oauth/register`) or
an `ApiToken`. `/.well-known/oauth-protected-resource` on the api surface is
what points a client that has never seen this server at the former.

## Guardrail tests

Several tests exist to hold a convention rather than a feature. Breaking one
means a rule was crossed, not that a behaviour regressed:

| Test | Holds |
|---|---|
| `SurfaceIsolationTest` | Each surface registers only its own routes |
| `AudienceMatrixTest` | Every route group × every audience, with an explicit public list |
| `NoInternalIdsTest` | No internal primary key reaches a response |
| `TenantSeamTest` | The tenant scope is applied and `tenant_id` is filled |
| `AuditLogTest` | Audit rows cannot be updated |
| CI's drift checks | The two generated artifacts above are current |

## Further reading

[anwendungsfalldiagramm.svg](anwendungsfalldiagramm.svg) ·
[benachrichtigungen-anwendungsfaelle.svg](benachrichtigungen-anwendungsfaelle.svg) ·
[deployment.md](deployment.md) ·
[branching.md](branching.md) ·
[documents.md](documents.md) ·
[queue.md](../apps/studio/docs/queue.md) ·
[media.md](../apps/studio/docs/media.md) ·
[database-grants.md](../apps/studio/docs/database-grants.md) ·
[cutover-runbook.md](../apps/studio/docs/cutover-runbook.md)
