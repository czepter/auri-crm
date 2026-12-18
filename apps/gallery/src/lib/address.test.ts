import { describe, expect, it, vi } from 'vitest'
import { galleryRef, legacyRedirect, unlockedRedirect } from './address'

describe('galleryRef', () => {
  it('keeps one slug under two prefixes apart', () => {
    expect(galleryRef('meier', 'afterwedding')).not.toBe(galleryRef('schulz', 'afterwedding'))
  })
})

describe('legacyRedirect', () => {
  it('sends an old link to the current address, query kept', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ path: 'meier/afterwedding' }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    const response = await legacyRedirect('https://api.example', 'afterwedding', 'req-1', new URL('https://bilder.example/g/afterwedding/download?preview=t'), '/download')

    expect(fetchMock.mock.calls[0][0]).toBe('https://api.example/api/gallery-address/afterwedding')
    expect(response.status).toBe(302)
    expect(response.headers.get('Location')).toBe('/meier/afterwedding/download?preview=t')
  })

  it('answers 404 when the api does not know the link', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 404 })))

    const response = await legacyRedirect('https://api.example', 'afterwedding', 'req-1', new URL('https://bilder.example/g/afterwedding'))

    expect(response.status).toBe(404)
  })
})

describe('legacyRedirect for a moved address', () => {
  it('asks the api for the former prefix~slug and keeps the query', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ path: 'meier-schulz/feier' }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    const response = await legacyRedirect('https://api.example', galleryRef('meier', 'afterwedding'), 'req-1', new URL('https://bilder.example/meier/afterwedding?set=s1'))

    expect(fetchMock.mock.calls[0][0]).toBe('https://api.example/api/gallery-address/meier~afterwedding')
    expect(response.headers.get('Location')).toBe('/meier-schulz/feier?set=s1')
  })
})

describe('unlockedRedirect', () => {
  const url = new URL('https://bilder.example/meier/feier?set=s1')

  it('keeps the gate when the address is the current one', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ path: 'meier/feier' }), { status: 200 })))

    expect(await unlockedRedirect('https://api.example', 'meier~feier', 'req-1', url, '/meier/feier')).toBeNull()
  })

  it('follows a gallery that moved', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ path: 'meier/neu' }), { status: 200 })))

    const response = await unlockedRedirect('https://api.example', 'meier~feier', 'req-1', url, '/meier/feier')

    expect(response?.headers.get('Location')).toBe('/meier/neu?set=s1')
  })

  it('sends an address with nothing behind it to the home page', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 404 })))

    const response = await unlockedRedirect('https://api.example', 'meier~feier', 'req-1', url, '/meier/feier')

    expect(response?.status).toBe(302)
    expect(response?.headers.get('Location')).toBe('/')
  })
})
