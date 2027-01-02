import { existsSync } from 'node:fs'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { isStudioHandoff, redeemStudioHandoff, studioPreviewCookieName, studioPreviewImageBase } from './studioPreview'

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('studioPreview', () => {
  it('recognizes only studio-once handoff tokens and normalizes cookie names', () => {
    expect(isStudioHandoff('studio-once.g1.1.999.nonce.sig')).toBe(true)
    expect(isStudioHandoff('preview.g1.1.999.sig')).toBe(false)
    expect(isStudioHandoff(null)).toBe(false)
    expect(studioPreviewCookieName('hochzeit~lena-tom')).toBe('studio_preview_hochzeit_lena-tom')
  })

  it('redeems a handoff via POST /studio-preview and returns null on 404', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(new Response(JSON.stringify({ pass: 'studio.g1.1.999.sig' }), { status: 200 }))
      .mockResolvedValueOnce(new Response(null, { status: 404 }))
    vi.stubGlobal('fetch', fetchMock)

    expect(await redeemStudioHandoff('http://api.test', 'g1', 'req-1', 'studio-once.g1.1.999.n.s')).toBe('studio.g1.1.999.sig')
    expect(await redeemStudioHandoff('http://api.test', 'g1', 'req-2', 'studio-once.g1.1.999.n.s')).toBeNull()
    expect(fetchMock).toHaveBeenCalledWith(
      'http://api.test/api/galleries/g1/studio-preview',
      expect.objectContaining({ method: 'POST' }),
    )
  })

  it('N-6 and B-4: encodes gallery ref path segments in internal API calls', async () => {
    const { buyPass } = await import('./viewPass')
    const { requestCode, confirm } = await import('./guest')
    const { requestDownloadLink, readDownloadLink } = await import('./download')
    const { downloadImage } = await import('./imageDownload')
    const { versionImageBase, draftImageBase } = await import('./images')
    const { signUpForPrerelease } = await import('./prerelease')
    const { countView } = await import('./views')

    const fetchMock = vi.fn().mockImplementation(async () => new Response(JSON.stringify({}), { status: 404 }))
    vi.stubGlobal('fetch', fetchMock)

    const evilRef = '../studio-settings?x=1#frag'
    const encoded = encodeURIComponent(evilRef)

    await redeemStudioHandoff('http://api.test', evilRef, 'req-1', 'studio-once.a.1.1.n.s')
    await buyPass('http://api.test', evilRef, 'req-2', 'pw')
    await requestCode('http://api.test', evilRef, 'req-3', 'a@b.test')
    await confirm('http://api.test', evilRef, 'req-4', { email: 'a@b.test', code: '123456' })
    await requestDownloadLink('http://api.test', evilRef, 'req-5', { email: 'a@b.test', size: 'web', pin: null }, null)
    await readDownloadLink('http://api.test', evilRef, 'req-6', 'tok')
    await downloadImage('http://api.test', evilRef, 'photo.jpg', null, null, null)
    await signUpForPrerelease('http://api.test', evilRef, 'req-7', 'a@b.test', '', 5)
    await countView('http://api.test', evilRef, 'v1', null, null)

    const urls = fetchMock.mock.calls.map(([url]) => String(url))
    expect(urls).toEqual([
      `http://api.test/api/galleries/${encoded}/studio-preview`,
      `http://api.test/api/galleries/${encoded}/passwort`,
      `http://api.test/api/galleries/${encoded}/guest`,
      `http://api.test/api/galleries/${encoded}/guest/bestaetigung`,
      `http://api.test/api/galleries/${encoded}/download/link`,
      `http://api.test/api/galleries/${encoded}/download-mail/tok`,
      `http://api.test/api/galleries/${encoded}/download/bild`,
      `http://api.test/api/galleries/${encoded}/benachrichtigung`,
      `http://api.test/api/galleries/${encoded}/aufruf`,
    ])
    expect(versionImageBase(evilRef)).toBe(`/api/gallery-versions/${encoded}/images`)
    expect(draftImageBase(evilRef)).toBe(`/api/galleries/${encoded}/entwurf-bilder`)
  })
})

describe('studio preview images', () => {
  it('are served by a route Astro registers', () => {
    const route = `../pages${studioPreviewImageBase('[ref]')}/[...key].ts`

    expect(existsSync(new URL(route, import.meta.url))).toBe(true)
    // Astro drops every file and folder whose name starts with "_".
    expect(route.split('/').filter((part) => part.startsWith('_'))).toEqual([])
  })
})
