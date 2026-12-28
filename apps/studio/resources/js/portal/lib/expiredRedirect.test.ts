// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { followRedirect, RedirectingError } from './expiredRedirect'
import { eachKey, listSender, privateInChunks, selectionGuard } from './selectionActions'
import { setPrivate } from './privateAssets'

describe('followRedirect', () => {
  afterEach(() => vi.restoreAllMocks())

  it('redirects on 403 and 401 responses carrying a relative redirect path', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { assign })

    const r403 = new Response(JSON.stringify({ message: 'Dieser Link gilt nicht mehr.', redirect: '/link/abgelaufen' }), {
      status: 403,
      headers: { 'Content-Type': 'application/json' },
    })
    expect(await followRedirect(r403)).toBe(true)
    expect(assign).toHaveBeenLastCalledWith('/link/abgelaufen')

    const r401 = new Response(JSON.stringify({ message: 'Dieser Link gilt nicht mehr.', redirect: '/anmelden' }), {
      status: 401,
      headers: { 'Content-Type': 'application/json' },
    })
    expect(await followRedirect(r401)).toBe(true)
    expect(assign).toHaveBeenLastCalledWith('/anmelden')
  })

  it('ignores non-auth errors and external redirect targets', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { assign })

    expect(await followRedirect(new Response(JSON.stringify({ redirect: '/link/abgelaufen' }), { status: 500 }))).toBe(false)
    expect(await followRedirect(new Response(JSON.stringify({ redirect: 'https://evil.example' }), { status: 403 }))).toBe(false)
    expect(await followRedirect(new Response(JSON.stringify({ redirect: '//evil.example' }), { status: 403 }))).toBe(false)
    expect(await followRedirect(new Response(JSON.stringify({ redirect: '/\\evil.example' }), { status: 403 }))).toBe(false)
    expect(await followRedirect(new Response(JSON.stringify({ redirect: '/link\n/evil' }), { status: 403 }))).toBe(false)
    expect(await followRedirect(new Response('plain text', { status: 403 }))).toBe(false)
    expect(assign).not.toHaveBeenCalled()
  })

  it('stops batch selection loops immediately and swallows RedirectingError inside selectionGuard', async () => {
    const assign = vi.fn()
    const fetchMock = vi.fn(async () => new Response(JSON.stringify({ message: 'Abgelaufen', redirect: '/link/abgelaufen' }), { status: 403 }))
    vi.stubGlobal('location', { assign })
    vi.stubGlobal('fetch', fetchMock)

    const guard = selectionGuard()
    const result = await guard.run(() => eachKey(['a', 'b', 'c'], (key) => listSender('/galerien/g1/eure-auswahl', 'herz')(key, true)))

    expect(result).toBeUndefined()
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(assign).toHaveBeenCalledWith('/link/abgelaufen')

    await expect(privateInChunks(['a', 'b'], true, (chunk, on) => setPrivate('/galerien/g1', chunk, on))).rejects.toBeInstanceOf(RedirectingError)
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })
})
