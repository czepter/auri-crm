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
})
