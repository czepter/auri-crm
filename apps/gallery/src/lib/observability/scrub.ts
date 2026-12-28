import type { Breadcrumb, Exception, RequestEventData } from '@sentry/node'

/** Sentry's own `Extras` and `Contexts` (`@sentry/core`) are plain records under the hood; not re-exported from `@sentry/node` itself. */
type Extras = Record<string, unknown>
type Contexts = Record<string, Record<string, unknown> | undefined>

/**
 * G-13's `before_send` hook — the Astro-side mirror of apps/studio's
 * App\Support\Observability\ScrubSensitiveData (config/sentry.php), which
 * this deliberately matches header-for-header and field-for-field rather
 * than inventing its own scrub vocabulary. Load-bearing here in a way it
 * isn't purely for hygiene on the Laravel side: this SSR process is a
 * confused deputy (issue G-13's own framing) — it forwards a guest's own
 * token and carries a read-only metadata key of its own, so an unscrubbed
 * event from this process is where both would leak.
 *
 * A pure function over a plain event object, not a class wired only through
 * Sentry.init — the same reason ScrubSensitiveData is tested directly
 * against a constructed Event rather than through a live capture.
 */
const REDACTED = '[Filtered]'

/** Header names redacted wherever they appear on a captured request. */
const SENSITIVE_HEADERS = [
  'authorization', // carries the guest's own bearer token (G-01's Sanctum guest token), forwarded on this SSR server's behalf
  'cookie',
  'x-guest-pass',
  'x-download-pass',
  'x-studio-preview',
  'x-service-key', // this SSR process's own read-only metadata credential — never a guest's, but no less a leak
  'x-guest-token',
]

/** Body-field and context names redacted wherever they appear, recursively. */
const SENSITIVE_FIELDS = [
  'password',
  'gallery_password',
  'pin',
  'gallery_pin',
  'guest_token',
  'service_key',
  'token',
  'code',
  'bestaetigung',
  'preview',
  'pass',
  'guest_pass',
  'email',
]

const SENSITIVE_QUERY_KEYS = ['signature', 'expires', 'bestaetigung', 'preview', 'pass', 'token', 'code']

interface ScrubbableEvent {
  request?: RequestEventData
  extra?: Extras
  message?: string
  breadcrumbs?: Breadcrumb[]
  exception?: { values?: Exception[] }
  tags?: Record<string, unknown>
  contexts?: Contexts
  transaction?: string
}

/**
 * Redacts signed URL query parameters and token-bearing path segments.
 * Also handles bare query_string values (without a leading `?`) and
 * URLs embedded inside error messages.
 */
export function scrubUrl(value: string): string {
  return value
    // A key written as %70ass or pass%5B%5D is still `pass` / `pass[]` to the server.
    .replace(/%(4[1-9A-F]|5[0-9ABD]|6[1-9A-F]|7[0-9A])/gi, (_, hex: string) => String.fromCharCode(Number.parseInt(hex, 16)))
    .replace(/(^|[?&])(signature|expires|bestaetigung|preview|pass|token|code)((?:\[[^\]]*\])?)=[^&#\s"']*/gi, `$1$2$3=${REDACTED}`)
    .replace(/(\/download-mail\/|\/downloads\/|\/preview\/|\/download\/mail\/|\/download\/email\/)[^/?#\s"']+/gi, `$1${REDACTED}`)
    .replace(
      /(\/download\/)(?:[0-9a-f]{64}(?=[/?#\s"']|$)|(?!(?:link|bild|pin|email|vorbereiten|mail)(?:[/?#\s"']|$))[^/?#\s"']+(?=\/?(?:[?#\s"']|$)))/gi,
      `$1${REDACTED}`,
    )
}

/**
 * Generic over the event type (rather than pinned to Sentry's `ErrorEvent`,
 * whose `type: undefined` discriminant only exists to distinguish it from a
 * transaction/profile/replay/feedback event) so this stays exactly what
 * `Sentry.init`'s `beforeSend` is typed to receive and return — including
 * from Sentry.init itself, where the inferred type is `ErrorEvent` — without
 * a cast at either call site.
 */
export function scrubEvent<T extends ScrubbableEvent>(event: T): T {
  const request = event.request

  if (request) {
    // Cookies never survive at all — there is no partial-redaction shape for
    // them worth keeping, same call apps/studio's ScrubSensitiveData makes.
    const { cookies: _cookies, ...rest } = request

    event.request = {
      ...rest,
      headers: request.headers ? scrubHeaders(request.headers) : request.headers,
      url: typeof request.url === 'string' ? scrubUrl(request.url) : request.url,
      query_string: request.query_string !== undefined ? scrubQueryString(request.query_string) : request.query_string,
      data: request.data !== undefined ? scrubValue(request.data) : request.data,
    }
  }

  if (typeof event.message === 'string') {
    event.message = scrubUrl(event.message)
  }

  if (typeof event.transaction === 'string') {
    event.transaction = scrubUrl(event.transaction)
  }

  if (Array.isArray(event.breadcrumbs)) {
    event.breadcrumbs = event.breadcrumbs.map((crumb) => ({
      ...crumb,
      ...(typeof crumb.message === 'string' ? { message: scrubUrl(crumb.message) } : {}),
      ...(crumb.data && typeof crumb.data === 'object' ? { data: scrubObject(crumb.data as Record<string, unknown>) } : {}),
    }))
  }

  if (Array.isArray(event.exception?.values)) {
    event.exception = {
      ...event.exception,
      values: event.exception.values.map((ex) => ({
        ...ex,
        ...(typeof ex.value === 'string' ? { value: scrubUrl(ex.value) } : {}),
      })),
    }
  }

  if (event.extra) {
    event.extra = scrubObject(event.extra)
  }

  if (event.tags) {
    event.tags = scrubTags(event.tags)
  }

  if (event.contexts) {
    event.contexts = scrubContexts(event.contexts)
  }

  return event
}

function scrubHeaders(headers: Record<string, string>): Record<string, string> {
  const scrubbed: Record<string, string> = {}

  for (const [name, value] of Object.entries(headers)) {
    scrubbed[name] = SENSITIVE_HEADERS.includes(name.toLowerCase()) ? REDACTED : scrubUrl(value)
  }

  return scrubbed
}

function scrubQueryString(query: RequestEventData['query_string']): RequestEventData['query_string'] {
  if (typeof query === 'string') {
    return scrubUrl(query)
  }

  if (Array.isArray(query)) {
    return query.map(([key, value]) => [
      key,
      isSensitiveQueryKey(key) ? REDACTED : typeof value === 'string' ? scrubUrl(value) : value,
    ]) as [string, string][]
  }

  if (query && typeof query === 'object') {
    const scrubbed: Record<string, string> = {}

    for (const [key, value] of Object.entries(query)) {
      scrubbed[key] = isSensitiveQueryKey(key)
        ? REDACTED
        : typeof value === 'string'
          ? scrubUrl(value)
          : String(scrubValue(value))
    }

    return scrubbed
  }

  return query
}

function isSensitiveField(key: string): boolean {
  return SENSITIVE_FIELDS.includes(key.toLowerCase())
}

function isSensitiveQueryKey(key: string): boolean {
  const lower = key.toLowerCase()
  return SENSITIVE_QUERY_KEYS.includes(lower) || SENSITIVE_FIELDS.includes(lower)
}

function scrubValue(value: unknown): unknown {
  if (typeof value === 'string') {
    return scrubUrl(value)
  }

  if (Array.isArray(value)) {
    return value.map((item) => scrubValue(item))
  }

  if (value !== null && typeof value === 'object') {
    return scrubObject(value as Record<string, unknown>)
  }

  return value
}

function scrubObject(data: Record<string, unknown>): Record<string, unknown> {
  const scrubbed: Record<string, unknown> = {}

  for (const [key, value] of Object.entries(data)) {
    scrubbed[key] = isSensitiveField(key) ? REDACTED : scrubValue(value)
  }

  return scrubbed
}

function scrubTags(tags: Record<string, unknown>): Record<string, unknown> {
  const scrubbed: Record<string, unknown> = {}

  for (const [key, value] of Object.entries(tags)) {
    scrubbed[key] = isSensitiveField(key) ? REDACTED : typeof value === 'string' ? scrubUrl(value) : value
  }

  return scrubbed
}

function scrubContexts(contexts: Contexts): Contexts {
  const scrubbed: Contexts = {}

  for (const [key, value] of Object.entries(contexts)) {
    scrubbed[key] = value && typeof value === 'object' ? scrubObject(value as Record<string, unknown>) : value
  }

  return scrubbed
}
