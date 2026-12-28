import { experimental_AstroContainer as AstroContainer } from 'astro/container'
import { afterEach, describe, expect, it, vi } from 'vitest'
import Gallery from './[prefix]/[galleryId].astro'
import Download from './[prefix]/[galleryId]/download/[token].astro'
import Former from './g/[galleryId].astro'
import Legacy from './[galleryId].astro'

const container = await AstroContainer.create()
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })
const studio = () => json({ mode: 'overview', studio: { name: 'Atelier Nordlicht' }, title: null })

function api({ home = studio, address }: { home?: () => Response | Promise<Response>; address?: string } = {}) {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url.includes('/api/gallery-home')) return home()
    if (url.includes('/api/gallery-address/') && address) return json({ path: address })
    return json({}, 404)
  }))
}

async function open(page: Parameters<typeof container.renderToResponse>[0], path: string, params: Record<string, string>) {
  const response = await container.renderToResponse(page, {
    params,
    request: new Request(`https://bilder.example${path}`),
    locals: { requestId: 'req-1' },
  })

  return {
    status: response.status,
    cache: response.headers.get('Cache-Control'),
    robots: response.headers.get('X-Robots-Tag'),
    location: response.headers.get('Location'),
    html: await response.text(),
  }
}

const gallery = () => open(Gallery, '/meier/feier', { prefix: 'meier', galleryId: 'feier' })

const offline = { status: 404, html: expect.stringContaining('Diese Galerie ist gerade nicht online.') }

afterEach(() => vi.unstubAllGlobals())

describe('offline gallery', () => {
  it('answers a withdrawn address like an unknown one, without its title', async () => {
    api({ home: () => json({ mode: 'overview', studio: { name: 'Atelier Nordlicht' }, title: 'Hochzeit Bahlmann' }) })
    const withdrawn = await gallery()
    api()
    const unknown = await gallery()

    expect(withdrawn).toEqual(unknown)
    expect(withdrawn).toMatchObject({ ...offline, cache: 'no-store', robots: 'noindex, nofollow' })
    expect(withdrawn.html).toContain('Frag bei Atelier Nordlicht nach')
    expect(withdrawn.html).not.toContain('Hochzeit Bahlmann')
  })

  it.each([
    ['answers 500', () => json({}, 500)],
    ['is unreachable', () => Promise.reject(new TypeError('fetch failed'))],
  ])('names no studio when the api %s', async (_, home) => {
    api({ home })
    const page = await gallery()

    expect(page).toMatchObject(offline)
    expect(page.html).toContain('Frag beim Studio nach')
  })

  it('covers an unknown download link', async () => {
    api()

    expect(await open(Download, '/meier/feier/download/x', { prefix: 'meier', galleryId: 'feier', token: 'x' })).toMatchObject(offline)
  })

  it.each([
    [Former, '/g/feier'],
    [Legacy, '/feier'],
  ])('covers an unknown old link and still follows a known one (%#)', async (page, path) => {
    api()
    expect(await open(page, path, { galleryId: 'feier' })).toMatchObject(offline)

    api({ address: 'meier/feier' })
    expect(await open(page, path, { galleryId: 'feier' })).toMatchObject({ status: 302, location: '/meier/feier' })
  })

  it('keeps the password gate on the current address', async () => {
    api({ address: 'meier/feier' })
    const page = await gallery()

    expect(page.status).toBe(200)
    expect(page.html).toContain('Galerie-Passwort')
    expect(page.html).not.toContain('nicht online')
  })

  it('renders 410 stale download links with gate design attributes and request-again button', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => {
      if (url.includes('/api/galleries/meier~feier/download-mail/tok123')) {
        return json({
          state: 'stale',
          gallery: { id: 'gal_1', title: 'Sommerhochzeit', cover: null },
          again: 'https://bilder.example/meier/feier/download',
        }, 410)
      }
      return json({}, 404)
    }))

    const page = await open(Download, '/meier/feier/download/tok123', { prefix: 'meier', galleryId: 'feier', token: 'tok123' })

    expect(page.status).toBe(410)
    expect(page.html).toContain('data-gcolour="dunkel"')
    expect(page.html).toContain('Die Bildauswahl wurde geändert.')
    expect(page.html).toContain('href="https://bilder.example/meier/feier/download"')
    expect(page.html).toContain('Bilder neu anfordern')
  })

  it('displays retry minutes in singular and plural when download or guest code requests are throttled', async () => {
    const published = {
      gallery: {
        public_id: 'gal_1',
        title: 'Sommerhochzeit',
        draft: false,
        design: { cover: 'links', type: 'serif', colour: 'dunkel', size: 'mittel', spacing: 'mittel', flow: 'zeilen' },
        cover: { key: 'a.jpg', focal: null },
        permissions: { favorites: true, comments: true, hide: false, share: false },
        intro: false,
        locked: false,
        downloads: true,
        downloadSizes: ['original', 'web'],
        downloadPin: false,
        downloadAfterPayment: false,
        sets: [],
        restricted: false,
        signinUrl: 'https://portal.example/anmelden',
        version: { public_id: 'ver_1', version: 1, published_at: '2026-06-01T10:00:00Z', assets: [{ key: 'a.jpg', width: 1000, height: 800 }] },
      },
    }

    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      if (url.endsWith('/download/link') && init?.method === 'POST') {
        return new Response(JSON.stringify({ sent: false, retryAfter: 45 }), { status: 429, headers: { 'Retry-After': '45' } })
      }
      if (url.endsWith('/guest') && init?.method === 'POST') {
        return new Response(JSON.stringify({ sent: false, retryAfter: 900 }), { status: 429, headers: { 'Retry-After': '900' } })
      }
      if (url.includes('/api/galleries/meier~feier')) {
        return json(published)
      }
      return json({}, 404)
    }))

    const dlForm = new FormData()
    dlForm.set('absicht', 'herunterladen')
    dlForm.set('download_email', 'anna@example.test')
    dlForm.set('size', 'original')

    const dlRes = await container.renderToResponse(Gallery, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier', { method: 'POST', body: dlForm }),
      locals: { requestId: 'req-dl' },
    })
    expect(await dlRes.text()).toContain('Zu viele Anfragen. Bitte in 1 Minute erneut versuchen.')

    const guestForm = new FormData()
    guestForm.set('absicht', 'anmelden')
    guestForm.set('gast_email', 'anna@example.test')
    guestForm.set('gast_name', 'Anna')

    const guestRes = await container.renderToResponse(Gallery, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier', { method: 'POST', body: guestForm }),
      locals: { requestId: 'req-guest' },
    })
    expect(await guestRes.text()).toContain('Zu viele Anfragen. Bitte in 15 Minuten erneut versuchen.')
  })
})
