// @vitest-environment happy-dom
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { router } from '@inertiajs/core'
import { mercure } from './mercureLive'

class FakeEventSource {
  static CLOSED = 2
  static opened: FakeEventSource[] = []
  readyState = 1
  listeners = new Map<string, ((event: unknown) => void)[]>()

  constructor(
    public url: string,
    public init?: EventSourceInit,
  ) {
    FakeEventSource.opened.push(this)
  }

  addEventListener(type: string, listener: (event: unknown) => void) {
    this.listeners.set(type, [...(this.listeners.get(type) ?? []), listener])
  }

  emit(type: string, data = '{}') {
    this.listeners.get(type)?.forEach((listener) => listener({ data }))
  }

  close() {
    this.readyState = FakeEventSource.CLOSED
  }
}

vi.stubGlobal('EventSource', FakeEventSource)

const channel = { name: 'crm/1', type: 'public' }
const flush = () => Promise.resolve()
let visibilityState: DocumentVisibilityState = 'visible'

Object.defineProperty(document, 'visibilityState', {
  configurable: true,
  get: () => visibilityState,
})

beforeEach(() => {
  FakeEventSource.opened = []
  visibilityState = 'visible'
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

it('shares one source per channel and routes by event type', async () => {
  const transport = mercure(() => '/hub')
  const changed = vi.fn()
  const other = vi.fn()

  transport.subscribe(channel, 'changed', changed)
  transport.subscribe(channel, 'other', other)
  await flush()

  expect(FakeEventSource.opened).toHaveLength(1)
  expect(FakeEventSource.opened[0].url).toBe('/hub?match=crm%2F1')
  expect(FakeEventSource.opened[0].init).toEqual({ withCredentials: true })

  FakeEventSource.opened[0].emit('changed', '{"a":1}')
  expect(changed).toHaveBeenCalledWith({ a: 1 })
  expect(other).not.toHaveBeenCalled()

  FakeEventSource.opened[0].emit('changed', 'nope')
  expect(changed).toHaveBeenLastCalledWith(undefined)
})

it('closes the source when the last subscriber leaves', async () => {
  const transport = mercure(() => '/hub')
  const first = transport.subscribe(channel, 'changed', vi.fn())
  const second = transport.subscribe(channel, 'other', vi.fn())
  await flush()

  first()
  expect(FakeEventSource.opened[0].readyState).toBe(1)
  second()
  expect(FakeEventSource.opened[0].readyState).toBe(FakeEventSource.CLOSED)
})

it('reopens a source the hub refused on the next subscription', async () => {
  const transport = mercure(() => '/hub')
  transport.subscribe(channel, 'changed', vi.fn())
  await flush()

  FakeEventSource.opened[0].close()
  transport.subscribe(channel, 'other', vi.fn())
  await flush()

  expect(FakeEventSource.opened).toHaveLength(2)
})

it('does nothing without a hub', async () => {
  const transport = mercure(() => null)

  expect(() => transport.subscribe(channel, 'changed', vi.fn())()).not.toThrow()
  await flush()
  expect(FakeEventSource.opened).toHaveLength(0)
})

it('reports connection changes from open and error', async () => {
  const transport = mercure(() => '/hub')
  const status = vi.fn()
  transport.onStatusChange!(status)
  transport.subscribe(channel, 'changed', vi.fn())
  await flush()

  FakeEventSource.opened[0].emit('error')
  FakeEventSource.opened[0].emit('open')

  expect(status.mock.calls).toEqual([[false], [true]])
})

it('recovers a CLOSED source after backoff via Inertia partial reload and re-opens it', async () => {
  vi.useFakeTimers()
  const reloadSpy = vi.spyOn(router, 'reload').mockImplementation((options) => {
    options?.onSuccess?.({} as never)
  })

  const transport = mercure(() => '/hub')
  const status = vi.fn()
  const changed = vi.fn()
  transport.onStatusChange!(status)
  const unsubscribe = transport.subscribe(channel, 'changed', changed)
  await flush()

  FakeEventSource.opened[0].emit('open')
  FakeEventSource.opened[0].close()
  FakeEventSource.opened[0].emit('error')

  expect(reloadSpy).not.toHaveBeenCalled()
  vi.advanceTimersByTime(1_000)

  expect(reloadSpy).toHaveBeenCalledWith(expect.objectContaining({ only: ['live'], preserveErrors: true }))
  expect(FakeEventSource.opened).toHaveLength(2)

  FakeEventSource.opened[1].emit('open')
  FakeEventSource.opened[1].emit('changed', '{"ok":true}')

  expect(status.mock.calls).toEqual([[true], [false], [true]])
  expect(changed).toHaveBeenCalledWith({ ok: true })
  unsubscribe()
})

it('waits while hidden and recovers immediately when the tab becomes visible', async () => {
  vi.useFakeTimers()
  visibilityState = 'hidden'
  const reload = vi.fn(({ onSuccess }: { onSuccess: () => void }) => onSuccess())
  const transport = mercure(() => '/hub', reload)
  const unsubscribe = transport.subscribe(channel, 'changed', vi.fn())
  await flush()

  FakeEventSource.opened[0].close()
  FakeEventSource.opened[0].emit('error')

  vi.advanceTimersByTime(60_000)
  expect(reload).not.toHaveBeenCalled()

  visibilityState = 'visible'
  document.dispatchEvent(new Event('visibilitychange'))

  expect(reload).toHaveBeenCalledTimes(1)
  expect(FakeEventSource.opened).toHaveLength(2)
  unsubscribe()
})

it('backs off exponentially across failed reload attempts', async () => {
  vi.useFakeTimers()
  let shouldFail = true
  const reload = vi.fn(({ onSuccess, onError }: { onSuccess: () => void; onError: () => void }) => {
    if (shouldFail) onError()
    else onSuccess()
  })

  const transport = mercure(() => '/hub', reload)
  const unsubscribe = transport.subscribe(channel, 'changed', vi.fn())
  await flush()

  FakeEventSource.opened[0].close()
  FakeEventSource.opened[0].emit('error')

  vi.advanceTimersByTime(1_000)
  expect(reload).toHaveBeenCalledTimes(1)

  vi.advanceTimersByTime(1_999)
  expect(reload).toHaveBeenCalledTimes(1)

  shouldFail = false
  vi.advanceTimersByTime(1)
  expect(reload).toHaveBeenCalledTimes(2)
  expect(FakeEventSource.opened).toHaveLength(2)
  unsubscribe()
})
