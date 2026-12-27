import type { LiveChannel, LiveTransport } from '@inertiajs/core'

type Source = {
  source: EventSource | null
  handlers: Map<string, Set<(payload: unknown) => void>>
  attached: WeakMap<EventSource, Set<string>>
}

const INITIAL_BACKOFF_MS = 1_000
const MAX_BACKOFF_MS = 30_000

function parse(data: string): unknown {
  try {
    return JSON.parse(data)
  } catch {
    return undefined
  }
}

function refreshSessionCookie({ onSuccess, onError }: { onSuccess: () => void; onError: () => void }): void {
  if (typeof window === 'undefined' || typeof fetch === 'undefined') {
    onError()
    return
  }

  // Plain fetch rather than router.reload(): refreshing the HttpOnly Mercure
  // cookie must not cancel an in-flight Inertia visit or emit X-Inertia-Partial-Data.
  fetch(window.location.href, { method: 'GET', credentials: 'same-origin' })
    .then((response) => (response.ok ? onSuccess() : onError()))
    .catch(() => onError())
}

export function mercure(
  hub: () => string | null,
  reload: (callbacks: { onSuccess: () => void; onError: () => void }) => void = refreshSessionCookie,
): LiveTransport {
  const sources = new Map<string, Source>()
  const status = new Set<(connected: boolean) => void>()
  let backoff = INITIAL_BACKOFF_MS
  let retryTimer: ReturnType<typeof setTimeout> | null = null
  let recovering = false
  let listeningVisibility = false

  const notify = (connected: boolean) => status.forEach((callback) => callback(connected))
  const isHidden = () => typeof document !== 'undefined' && document.visibilityState === 'hidden'
  const hasClosed = () => [...sources.values()].some((record) => record.source !== null && record.source.readyState === EventSource.CLOSED)

  function clearRetry() {
    if (retryTimer !== null) {
      clearTimeout(retryTimer)
      retryTimer = null
    }
  }

  function onVisibilityChange() {
    if (!isHidden() && hasClosed()) {
      recover()
    }
  }

  function syncVisibilityListener() {
    if (typeof document === 'undefined') return

    if (sources.size > 0 && !listeningVisibility) {
      document.addEventListener('visibilitychange', onVisibilityChange)
      listeningVisibility = true
    } else if (sources.size === 0 && listeningVisibility) {
      document.removeEventListener('visibilitychange', onVisibilityChange)
      listeningVisibility = false
    }
  }

  function scheduleRecovery() {
    if (retryTimer !== null || recovering || !hasClosed() || isHidden()) return

    const delay = backoff
    backoff = Math.min(backoff * 2, MAX_BACKOFF_MS)
    retryTimer = setTimeout(() => {
      retryTimer = null
      if (!isHidden()) recover()
    }, delay)
  }

  function recover() {
    if (recovering || !hasClosed() || isHidden()) return

    clearRetry()
    recovering = true

    reload({
      onSuccess: () => {
        recovering = false
        sources.forEach((record, name) => {
          if (record.source === null || record.source.readyState === EventSource.CLOSED) {
            open(name, record)
          }
        })
      },
      onError: () => {
        recovering = false
        scheduleRecovery()
      },
    })
  }

  // Event types are attached lazily: a source opened for one event gets the
  // next one added to it, not a second connection.
  function attach(record: Source, source: EventSource) {
    const done = record.attached.get(source) ?? new Set<string>()
    record.attached.set(source, done)

    record.handlers.forEach((handlers, event) => {
      if (done.has(event)) return

      done.add(event)
      source.addEventListener(event, (message) => {
        const payload = parse((message as MessageEvent<string>).data)
        handlers.forEach((handler) => handler(payload))
      })
    })
  }

  function open(name: string, record: Source) {
    if (sources.get(name) !== record) return

    if (record.source === null || record.source.readyState === EventSource.CLOSED) {
      const url = hub()

      if (url === null) {
        record.source = null
        return
      }

      const source = new EventSource(`${url}?match=${encodeURIComponent(name)}`, { withCredentials: true })
      record.source = source
      source.addEventListener('open', () => {
        if (record.source !== source) return
        backoff = INITIAL_BACKOFF_MS
        if (!hasClosed()) clearRetry()
        notify(true)
      })
      source.addEventListener('error', () => {
        if (record.source !== source) return
        notify(false)
        if (source.readyState === EventSource.CLOSED) {
          scheduleRecovery()
        }
      })
    }

    attach(record, record.source)
  }

  return {
    subscribe(channel: LiveChannel, event, handler) {
      const name = channel.name
      const record = sources.get(name) ?? { source: null, handlers: new Map(), attached: new WeakMap() }
      sources.set(name, record)
      syncVisibilityListener()

      const handlers = record.handlers.get(event) ?? new Set()
      handlers.add(handler)
      record.handlers.set(event, handlers)

      // Inertia subscribes while it swaps the page, before the framework's own
      // copy of that page (where the hub url lives) has been updated.
      queueMicrotask(() => open(name, record))

      return () => {
        handlers.delete(handler)
        if (handlers.size === 0) record.handlers.delete(event)

        if (record.handlers.size === 0) {
          record.source?.close()
          record.source = null
          sources.delete(name)
          if (!hasClosed()) clearRetry()
          syncVisibilityListener()
        }
      }
    },

    onStatusChange(callback) {
      status.add(callback)

      return () => status.delete(callback)
    },
  }
}
