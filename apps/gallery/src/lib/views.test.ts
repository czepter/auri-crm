import { afterEach, describe, expect, it, vi } from 'vitest'
import { countView } from './views'

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('countView', () => {
  it('posts the view with both passes', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 204 }))
    vi.stubGlobal('fetch', fetchMock)

    await countView('https://api.example', 'p~hochzeit', 'ver_abc', 'v.pass', 'g.pass')

    expect(fetchMock).toHaveBeenCalledWith('https://api.example/api/galleries/p~hochzeit/aufruf', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: 'Bearer v.pass' },
      body: JSON.stringify({ guest_pass: 'g.pass' }),
      keepalive: true,
    })
  })

  it('sends nothing for the studio preview of a draft', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    await countView('https://api.example', 'p~hochzeit', null, null, null)

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('stays silent when the call fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('offline')))

    await expect(countView('https://api.example', 'p~hochzeit', 'ver_abc', null, null)).resolves.toBeUndefined()
  })
})
