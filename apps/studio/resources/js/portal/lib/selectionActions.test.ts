// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { favoriteSelection, listSelection, listSender, PRIVATE_CHUNK, privateInChunks, selectionGuard } from './selectionActions'

/** A server holding one list, failing the keys it is told to. */
function server(stored: string[], failing: string[] = []) {
  const keys = new Set(stored)
  const calls: [string, boolean][] = []
  const send = async (key: string, on: boolean) => {
    calls.push([key, on])
    if (failing.includes(key)) return false
    on ? keys.add(key) : keys.delete(key)
    return true
  }

  return { keys, calls, send, failing }
}

describe('listSender', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('sends the state asked for and fails on 409, 422, 500 and a dropped connection', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const send = listSender('/galerien/g1/eure-auswahl', 'herz')

    fetchMock.mockResolvedValueOnce(new Response('{"on":true}', { status: 200 }))
    expect(await send('a', true)).toBe(true)
    expect(fetchMock.mock.calls[0]![0]).toBe('/galerien/g1/eure-auswahl/listen/herz/bild')
    expect(JSON.parse(fetchMock.mock.calls[0]![1].body)).toEqual({ key: 'a', on: true })

    for (const status of [409, 422, 500]) {
      fetchMock.mockResolvedValueOnce(new Response('{}', { status }))
      expect(await send('a', true)).toBe(false)
    }

    fetchMock.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    expect(await favoriteSelection(['a'], [], true, send)).toEqual({ failed: ['a'], message: 'gallery.favoritesFailed' })
  })
})

describe('favoriteSelection', () => {
  it('saves all and says so', async () => {
    const s = server(['a'])

    expect(await favoriteSelection(['a', 'b', 'c'], [...s.keys], true, s.send)).toEqual({ failed: [], message: 'gallery.favoriteSaved' })
    expect(s.calls).toEqual([['b', true], ['c', true]])
  })

  it('tells part from all when setting fails, a single picture counting as all', async () => {
    expect((await favoriteSelection(['a', 'b'], [], true, server([], ['b']).send)).message).toBe('gallery.favoritesPartlyFailed')
    expect((await favoriteSelection(['a', 'b'], [], true, server([], ['a', 'b']).send)).message).toBe('gallery.favoritesFailed')
    expect((await favoriteSelection(['a'], [], true, server([], ['a']).send)).message).toBe('gallery.favoritesFailed')
  })

  it('tells part from all when removing fails', async () => {
    expect((await favoriteSelection(['a', 'b'], ['a', 'b'], false, server(['a', 'b'], ['b']).send)).message).toBe('gallery.favoritesPartlyRemoved')
    expect((await favoriteSelection(['a', 'b'], ['a', 'b'], false, server(['a', 'b'], ['a', 'b']).send)).message).toBe('gallery.favoritesRemoveFailed')
    expect((await favoriteSelection(['a'], ['a'], false, server(['a'], ['a']).send)).message).toBe('gallery.favoritesRemoveFailed')
  })

  it.each([
    ['removing', ['a', 'b', 'c'], false, []],
    ['setting', [], true, ['a', 'b', 'c']],
  ])('finishes %s on a second attempt with the selection unchanged', async (_, stored, on, end) => {
    const guard = selectionGuard()
    const selection = ['a', 'b', 'c']
    const s = server(stored, ['c'])
    const attempt = () => favoriteSelection(selection, [...s.keys], guard.direction('favorite', () => !selection.every((k) => s.keys.has(k))), s.send)

    expect((await attempt()).failed).toEqual(['c'])
    s.failing.length = 0
    expect(await attempt()).toEqual({ failed: [], message: on ? 'gallery.favoriteSaved' : 'gallery.favoriteRemoved' })
    expect([...s.keys].sort()).toEqual(end)
  })

  it('decides afresh once the selection changed', () => {
    const guard = selectionGuard()

    expect(guard.direction('favorite', () => false)).toBe(false)
    expect(guard.direction('favorite', () => true)).toBe(false)
    guard.forget()
    expect(guard.direction('favorite', () => true)).toBe(true)
  })
})

describe('selectionGuard', () => {
  it('starts nothing while an action runs', async () => {
    const guard = selectionGuard()
    const s = server([])
    let release!: () => void
    const held = new Promise<void>((resolve) => (release = resolve))
    const slow = async (key: string, on: boolean) => (await held, s.send(key, on))

    const first = guard.run(() => favoriteSelection(['a', 'b'], [], true, slow))
    expect(await guard.run(() => favoriteSelection(['a', 'b'], [], true, slow))).toBeUndefined()
    expect(await guard.run(() => listSelection(['a'], [], (key) => slow(key, true)))).toBeUndefined()
    expect(await guard.run(() => privateInChunks(['a'], true, async () => null))).toBeUndefined()
    release()

    expect((await first)!.message).toBe('gallery.favoriteSaved')
    expect(s.calls).toEqual([['a', true], ['b', true]])
    expect(await guard.run(async () => 'next')).toBe('next')
  })
})

describe('listSelection', () => {
  it('adds what is missing and has nothing more to say', async () => {
    const s = server(['a'])

    expect(await listSelection(['a', 'b'], [...s.keys], (key) => s.send(key, true))).toEqual({ failed: [], message: null })
    expect(s.calls).toEqual([['b', true]])
  })

  it('tells part from all and adds only the rest on a second attempt', async () => {
    const s = server([], ['c'])
    const add = (key: string) => s.send(key, true)

    expect((await listSelection(['a', 'b', 'c'], [...s.keys], add)).message).toBe('gallery.listPartlyFailed')
    expect((await listSelection(['c'], [], add)).message).toBe('gallery.listFailed')
    s.failing.length = 0
    s.calls.length = 0
    expect((await listSelection(['a', 'b', 'c'], [...s.keys], add)).message).toBeNull()
    expect(s.calls).toEqual([['c', true]])
    expect([...s.keys].sort()).toEqual(['a', 'b', 'c'])
  })
})

describe('privateInChunks', () => {
  const keys = (n: number) => Array.from({ length: n }, (_, i) => `k${i}`)

  /** The real route: at most PRIVATE_CHUNK keys, refused chunks by index. */
  function route(failing: number[] = []) {
    const stored = new Set<string>()
    const sizes: number[] = []
    const send = async (chunk: string[], on: boolean) => {
      sizes.push(chunk.length)
      if (chunk.length > PRIVATE_CHUNK || failing.includes(sizes.length - 1)) return null
      const changed = chunk.filter((key) => stored.has(key) !== on)
      changed.forEach((key) => (on ? stored.add(key) : stored.delete(key)))
      return { changed, private: [...stored] }
    }

    return { stored, sizes, send }
  }

  it('splits more than 500 and counts all of them', async () => {
    const r = route()
    const result = await privateInChunks(keys(1201), true, r.send)

    expect(r.sizes).toEqual([500, 500, 201])
    expect(result.changed).toHaveLength(1201)
    expect(result.message).toBeNull()
    expect(r.stored.size).toBe(1201)
  })

  it('takes every picture back on undo, in chunks too', async () => {
    const r = route()
    const done = await privateInChunks(keys(1201), true, r.send)
    const undone = await privateInChunks(done.changed, false, r.send)

    expect(r.sizes.slice(3)).toEqual([500, 500, 201])
    expect(undone.message).toBeNull()
    expect(r.stored.size).toBe(0)
  })

  it('says part when a chunk fails and makes the rest private on a second attempt', async () => {
    const r = route([1])
    const result = await privateInChunks(keys(1201), true, r.send)

    expect(result.message).toBe('gallery.privatePartlyFailed')
    expect(result.failed).toHaveLength(500)
    expect(r.stored.size).toBe(701)

    const retry = await privateInChunks(keys(1201).filter((key) => !r.stored.has(key)), true, r.send)
    expect(retry.message).toBeNull()
    expect(retry.changed).toHaveLength(500)
    expect(r.stored.size).toBe(1201)
  })

  it('keeps "Nicht gespeichert" when nothing was saved', async () => {
    expect((await privateInChunks(keys(1201), true, route([0, 1, 2]).send)).message).toBe('gallery.privateFailed')
    expect((await privateInChunks(['a'], true, async () => null)).message).toBe('gallery.privateFailed')
  })
})
