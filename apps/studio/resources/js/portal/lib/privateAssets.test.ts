// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { markSheetSeen, setPrivate, sheetPending, toChange } from './privateAssets'

function memory(): Storage {
  const data = new Map<string, string>()

  return { getItem: (k: string) => data.get(k) ?? null, setItem: (k: string, v: string) => void data.set(k, v) } as Storage
}

describe('sheetPending', () => {
  it('shows until it was seen on this device', () => {
    const store = memory()

    expect(sheetPending(store)).toBe(true)
    markSheetSeen(store)
    expect(sheetPending(store)).toBe(false)
  })
})

describe('toChange', () => {
  it('keeps what the action would flip', () => {
    expect(toChange(['a', 'b', 'c'], new Set(['b']), true)).toEqual(['a', 'c'])
    expect(toChange(['a', 'b', 'c'], new Set(['b']), false)).toEqual(['b'])
  })
})

describe('setPrivate', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('posts the keys and returns what the server changed', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ changed: ['a'], private: ['a'] }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    expect(await setPrivate('/galerien/g1', ['a'], true)).toEqual({ changed: ['a'], private: ['a'] })
    expect(fetchMock.mock.calls[0]![0]).toBe('/galerien/g1/privat')
    expect(JSON.parse(fetchMock.mock.calls[0]![1].body)).toEqual({ keys: ['a'], private: true })
  })

  it('answers null when the server refuses', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 404 })))

    expect(await setPrivate('/galerien/g1', ['a'], true)).toBeNull()
  })
})
