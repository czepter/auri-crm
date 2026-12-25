import { afterEach, describe, expect, it, vi } from 'vitest'
import { dropHeldFavorite, fetchFavorites, guestId, heldFavoriteOnLoad, holdFavorite, markFavorite, type GuestIdStore, type HeldFavoriteStore } from './favorites'

/** An in-memory stand-in for localStorage — vitest's `node` environment has no real one. */
function memoryStore(): GuestIdStore {
  const values = new Map<string, string>()

  return {
    getItem: (key) => values.get(key) ?? null,
    setItem: (key, value) => void values.set(key, value),
  }
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('guestId', () => {
  it('mints a fresh id and persists it when the store holds none yet', () => {
    const store = memoryStore()

    const id = guestId(store)

    expect(id).toMatch(/^[0-9a-f-]{36}$/)
    expect(store.getItem('gallery_guest_id')).toBe(id)
  })

  it('returns the same id on every later call, never minting a second one', () => {
    const store = memoryStore()

    const first = guestId(store)
    const second = guestId(store)

    expect(second).toBe(first)
  })

  it('reuses whatever the store already held, rather than overwriting it', () => {
    const store = memoryStore()
    store.setItem('gallery_guest_id', 'already-a-guest')

    expect(guestId(store)).toBe('already-a-guest')
  })
})

describe('fetchFavorites', () => {
  it('returns the favorited keys the api reports for this guest', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ favorited: ['a.jpg', 'b.jpg'] }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    const keys = await fetchFavorites('https://api.example', 'ver_abc', null, 'g.1.2.sig')

    expect(keys).toEqual(new Set(['a.jpg', 'b.jpg']))
    expect(fetchMock).toHaveBeenCalledWith(
      'https://api.example/api/gallery-versions/ver_abc/favorites?guest_pass=g.1.2.sig',
      { headers: {} },
    )
  })

  // Ohne Anmeldung gibt es nichts zu holen — und die api anzurufen, um eine
  // leere Liste zu bekommen, ist ein Aufruf zu viel.
  it('asks nothing at all when nobody is signed in', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    expect(await fetchFavorites('https://api.example', 'ver_abc', null, null)).toEqual(new Set())
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('degrades to an empty set on a failed response, rather than throwing', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('', { status: 500 })))

    expect(await fetchFavorites('https://api.example', 'ver_abc', null, 'g.1.2.sig')).toEqual(new Set())
  })

  it('degrades to an empty set when the network call itself rejects', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')))

    expect(await fetchFavorites('https://api.example', 'ver_abc', null, 'g.1.2.sig')).toEqual(new Set())
  })
})

describe('markFavorite', () => {
  const mark = (on = true, guestPass: string | null = 'g.1.2.sig') =>
    markFavorite('https://api.example', 'ver_abc', 'galleries/g 1/a.jpg', on, null, guestPass)

  it('posts the wanted state with the guest pass and the encoded key, resolving to what the api holds', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ favorited: true }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    expect(await mark(true)).toBe(true)
    expect(fetchMock).toHaveBeenCalledWith(
      'https://api.example/api/gallery-versions/ver_abc/favorites/galleries/g%201/a.jpg',
      expect.objectContaining({
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ guest_pass: 'g.1.2.sig', favorited: true }),
      }),
    )
  })

  it('asks for the sign-in without calling the api when nobody is signed in', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    expect(await mark(true, null)).toBe('signin')
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('asks for the sign-in when the api refuses an expired or invalid pass', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{"message":"Forbidden"}', { status: 403 })))
    expect(await mark(false)).toBe('signin')

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{"message":"Unauthenticated."}', { status: 401 })))
    expect(await mark(false)).toBe('signin')
  })

  // Der Fehler aus AURIC-111: eine HTML-Seite, an der response.json() zerbrach.
  it('reports a failure instead of throwing when the network or the server breaks', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    expect(await mark()).toBe('failed')

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('<!DOCTYPE html>', { status: 500 })))
    expect(await mark()).toBe('failed')
  })
})

describe('held favorite', () => {
  function storage(): HeldFavoriteStore {
    const values = new Map<string, string>()

    return {
      getItem: (key: string) => values.get(key) ?? null,
      setItem: (key: string, value: string) => void values.set(key, value),
      removeItem: (key: string) => void values.delete(key),
    }
  }

  it('is handed out exactly once after the sign-in', () => {
    const store = storage()
    holdFavorite(store, 'g1', 'a.jpg')

    expect(heldFavoriteOnLoad(store, 'g1', true, false)).toBe('a.jpg')
    expect(heldFavoriteOnLoad(store, 'g1', true, false)).toBeNull()
  })

  it('survives the reloads while the sign-in sheet is still open', () => {
    const store = storage()
    holdFavorite(store, 'g1', 'a.jpg')

    expect(heldFavoriteOnLoad(store, 'g1', false, true)).toBeNull()
    expect(heldFavoriteOnLoad(store, 'g1', true, false)).toBe('a.jpg')
  })

  it('is gone after a cancelled or abandoned sign-in', () => {
    const store = storage()
    holdFavorite(store, 'g1', 'a.jpg')
    dropHeldFavorite(store, 'g1')
    expect(heldFavoriteOnLoad(store, 'g1', true, false)).toBeNull()

    holdFavorite(store, 'g1', 'a.jpg')
    expect(heldFavoriteOnLoad(store, 'g1', false, false)).toBeNull()
    expect(heldFavoriteOnLoad(store, 'g1', true, false)).toBeNull()
  })

  it('belongs to one gallery only', () => {
    const store = storage()
    holdFavorite(store, 'g1', 'a.jpg')

    expect(heldFavoriteOnLoad(store, 'g2', true, false)).toBeNull()
    expect(heldFavoriteOnLoad(store, 'g1', true, false)).toBe('a.jpg')
  })
})
