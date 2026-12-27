import { experimental_AstroContainer as AstroContainer } from 'astro/container'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { GET as up } from './up'
import Home from './index.astro'
import Gallery from './[prefix]/[galleryId].astro'
import { GATE_DESIGN } from '../lib/design'

const container = await AstroContainer.create()
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })

function homeOverview(website: string | null) {
  return {
    mode: 'overview',
    noindex: false,
    studio: {
      name: 'Atelier Nordlicht',
      logo: null,
      website,
      impressum: 'https://portal.example/impressum',
      datenschutz: null,
    },
    design: GATE_DESIGN,
    categories: [],
    category: null,
    more: false,
    galleries: [],
  }
}

function publishedGallery() {
  return {
    gallery: {
      public_id: 'gal_123',
      title: 'Hochzeit Nordlicht',
      draft: false,
      design: GATE_DESIGN,
      cover: { key: null, focal: null },
      permissions: { favorites: true, comments: true, hide: false, share: false },
      intro: false,
      locked: false,
      downloads: false,
      downloadSizes: [],
      downloadPin: false,
      downloadAfterPayment: false,
      sets: [{ id: 's1', name: 'Trauung', description: null }],
      restricted: false,
      signinUrl: 'https://portal.example/anmelden',
      version: {
        public_id: 'ver_123',
        version: 1,
        published_at: '2026-08-01T12:00:00Z',
        assets: [],
      },
    },
  }
}

afterEach(() => vi.unstubAllGlobals())

describe('up healthcheck', () => {
  it('returns 200 ok without hitting the API', async () => {
    const fetchSpy = vi.fn()
    vi.stubGlobal('fetch', fetchSpy)

    const response = await up({} as Parameters<typeof up>[0])

    expect(response.status).toBe(200)
    expect(await response.text()).toBe('ok')
    expect(fetchSpy).not.toHaveBeenCalled()
  })
})

describe('home studio website rendering', () => {
  it('normalizes a schemeless domain into an absolute https link', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => json(homeOverview('atelier-nordlicht.de'))))

    const response = await container.renderToResponse(Home, {
      request: new Request('https://bilder.example/'),
      locals: { requestId: 'req-1' },
    })
    const html = await response.text()

    expect(response.status).toBe(200)
    expect(html).toContain('href="https://atelier-nordlicht.de/"')
    expect(html).toContain('>atelier-nordlicht.de</a>')
  })

  it('omits malformed legacy website strings instead of crashing SSR with 500', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => json(homeOverview('http://[::1'))))

    const response = await container.renderToResponse(Home, {
      request: new Request('https://bilder.example/'),
      locals: { requestId: 'req-1' },
    })

    expect(response.status).toBe(200)
    expect(await response.text()).toContain('Atelier Nordlicht')
  })
})

describe('guest confirmation token protection', () => {
  it('does not consume ?bestaetigung on GET and exchanges it via POST with clean 303 redirect', async () => {
    const calls: { url: string; method: string; body?: string }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({
        url,
        method: init?.method ?? 'GET',
        body: typeof init?.body === 'string' ? init.body : undefined,
      })

      if (url.endsWith('/api/galleries/meier~feier')) return json(publishedGallery())
      if (url.endsWith('/api/galleries/meier~feier/guest/bestaetigung')) {
        return json({ confirmed: true, name: 'Anna', email: 'anna@example.test', pass: 'guest-pass-signed' })
      }

      return json({}, 404)
    }))

    const getResponse = await container.renderToResponse(Gallery, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier?bestaetigung=tok-single-use&set=s1'),
      locals: { requestId: 'req-1' },
    })
    const getHtml = await getResponse.text()

    expect(getResponse.status).toBe(200)
    expect(calls.some((c) => c.url.includes('/guest/bestaetigung'))).toBe(false)
    expect(getHtml).toContain('name="absicht" value="bestaetigen_link"')
    expect(getHtml).toContain('name="token" value="tok-single-use"')

    const form = new FormData()
    form.set('absicht', 'bestaetigen_link')
    form.set('token', 'tok-single-use')
    form.set('anonym', 'anon-1')

    const postResponse = await container.renderToResponse(Gallery, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier?bestaetigung=tok-single-use&set=s1', {
        method: 'POST',
        body: form,
      }),
      locals: { requestId: 'req-2' },
    })

    expect(postResponse.status).toBe(303)
    expect(postResponse.headers.get('Location')).toBe('/meier/feier?set=s1')
    const confirmCall = calls.find((c) => c.url.includes('/guest/bestaetigung'))
    expect(confirmCall?.method).toBe('POST')
    expect(JSON.parse(confirmCall!.body!)).toMatchObject({
      token: 'tok-single-use',
      anonymous_id: 'anon-1',
    })
    const astroCookies = Reflect.get(postResponse, Symbol.for('astro.cookies')) as { headers: () => Iterable<string> } | undefined
    const setCookies = [...postResponse.headers.getSetCookie(), ...(astroCookies ? astroCookies.headers() : [])].join('; ')
    expect(setCookies).toContain('guest-pass-signed')
  })
})
