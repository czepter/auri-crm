import { experimental_AstroContainer as AstroContainer } from 'astro/container'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchFavorites, markFavorite } from './favorites'
import { fetchComments, postComment } from './comments'
import GalleryPage from '../pages/[prefix]/[galleryId].astro'

const container = await AstroContainer.create()

function memoryStore(initial: Record<string, string> = {}) {
  const data = new Map(Object.entries(initial))
  return {
    getItem: (k: string) => data.get(k) ?? null,
    setItem: (k: string, v: string) => { data.set(k, v) },
    removeItem: (k: string) => { data.delete(k) },
  }
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('apps/gallery engagement with gate off and gate on', () => {
  it('gate off: fetches and toggles favorites with guest_id without guestPass', async () => {
    const store = memoryStore({ gallery_guest_id: 'anon-browser-1' })
    vi.stubGlobal('localStorage', store)

    const seen: { url: string; body?: string }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      seen.push({ url, body: init?.body ? String(init.body) : undefined })
      if (init?.method === 'POST') {
        return new Response(JSON.stringify({ favorited: true }), { status: 200 })
      }
      return new Response(JSON.stringify({ favorited: ['g/a.jpg'] }), { status: 200 })
    }))

    const favs = await fetchFavorites('https://api.test', 'v1', null, null, false)
    expect([...favs]).toEqual(['g/a.jpg'])
    expect(seen[0].url).toContain('guest_id=anon-browser-1')

    const toggled = await markFavorite('https://api.test', 'v1', 'g/a.jpg', true, null, null, false)
    expect(toggled).toBe(true)
    expect(JSON.parse(seen[1].body!)).toMatchObject({ guest_id: 'anon-browser-1', favorited: true })
  })

  it('gate on: requires guestPass for favorites and refuses without it', async () => {
    const fetchSpy = vi.fn()
    vi.stubGlobal('fetch', fetchSpy)

    const toggled = await markFavorite('https://api.test', 'v1', 'g/a.jpg', true, null, null, true)
    expect(toggled).toBe('signin')
    expect(fetchSpy).not.toHaveBeenCalled()
  })

  it('posts comments with name when gate is off, preserves studio flag, and surfaces failure status', async () => {
    const store = memoryStore({ gallery_guest_id: 'anon-browser-1' })
    vi.stubGlobal('localStorage', store)

    const seen: { url: string; body?: string }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      seen.push({ url, body: init?.body ? String(init.body) : undefined })
      if (init?.method === 'POST') {
        return new Response(JSON.stringify({
          comment: { body: 'Schön', author: 'Onkel Bernd', own: true, studio: false, created_at: '2026-12-28T10:00:00Z' },
        }), { status: 201 })
      }
      return new Response(JSON.stringify({
        comments: [
          { body: 'Antwort', author: 'Atelier Nordlicht', own: false, studio: true, created_at: '2026-12-28T10:01:00Z' },
        ],
      }), { status: 200 })
    }))

    const list = await fetchComments('https://api.test', 'v1', 'g/a.jpg', null, null, false)
    expect(seen[0].url).toContain('guest_id=anon-browser-1')
    expect(list[0].studio).toBe(true)

    const posted = await postComment('https://api.test', 'v1', 'g/a.jpg', 'Schön', null, null, {
      name: 'Onkel Bernd',
      requiresVerifiedEmail: false,
    })
    expect(posted.ok).toBe(true)
    expect(JSON.parse(seen[1].body!)).toMatchObject({
      guest_id: 'anon-browser-1',
      name: 'Onkel Bernd',
      asset_key: 'g/a.jpg',
      body: 'Schön',
    })

    // Failure returns structured error instead of silent null
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: 'Too Many Requests' }), { status: 429 })))
    const failed = await postComment('https://api.test', 'v1', 'g/a.jpg', 'Spam', null, null, {
      name: 'Onkel Bernd',
      requiresVerifiedEmail: false,
    })
    expect(failed.ok).toBe(false)
    if (!failed.ok) {
      expect(failed.status).toBe(429)
    }
  })

  it('SSR gallery page renders tile heart & name+comment form when gate is off, and email-only sign-in when gate is on', async () => {
    const galleryPayload = (requiresVerifiedEmail: boolean) => ({
      gallery: {
        public_id: 'gal-1',
        title: 'Hochzeit',
        draft: false,
        design: { theme: 'dark', cover: 'zentriert', flow: 'zeilen', typography: 'klassisch', spacing: 'mittel' },
        cover: { key: 'g/a.jpg', focal: null },
        permissions: { favorites: true, comments: true, hide: false, share: true },
        intro: false,
        locked: false,
        requiresVerifiedEmail,
        downloads: false,
        downloadSizes: [],
        downloadPin: false,
        downloadAfterPayment: false,
        sets: [],
        restricted: false,
        signinUrl: 'https://portal.test/anmelden',
        version: {
          public_id: 'ver-1',
          version: 1,
          published_at: '2026-12-28T10:00:00Z',
          assets: [{ key: 'g/a.jpg', set: null, width: 200, height: 100 }],
        },
      },
    })

    // Gate OFF
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(galleryPayload(false)), { status: 200 })))
    const openResp = await container.renderToResponse(GalleryPage, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier'),
      locals: { requestId: 'req-1' },
    })
    const openHtml = await openResp.text()
    expect(openHtml).toContain('data-fav')
    expect(openHtml).toContain('data-lb-comment-name')
    expect(openHtml).toContain('data-lb-comment-input')

    // Gate ON: sign-in sheet asks only for email, NOT a required name
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(galleryPayload(true)), { status: 200 })))
    const gatedResp = await container.renderToResponse(GalleryPage, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier'),
      locals: { requestId: 'req-2' },
    })
    const gatedHtml = await gatedResp.text()
    expect(gatedHtml).toContain('id="anmelden-email"')
    expect(gatedHtml).not.toContain('name="gast_name"')
    expect(gatedHtml).not.toContain('deinen Namen und deine E-Mail')
  })

  it('SSR gallery confirm without stored name keeps comment name input visible and never leaks an unconfirmed name', async () => {
    const galleryPayload = {
      gallery: {
        public_id: 'gal-1',
        title: 'Hochzeit',
        draft: false,
        design: { theme: 'dark', cover: 'zentriert', flow: 'zeilen', typography: 'klassisch', spacing: 'mittel' },
        cover: { key: 'g/a.jpg', focal: null },
        permissions: { favorites: true, comments: true, hide: false, share: true },
        intro: false,
        locked: false,
        requiresVerifiedEmail: true,
        downloads: false,
        downloadSizes: [],
        downloadPin: false,
        downloadAfterPayment: false,
        sets: [],
        restricted: false,
        signinUrl: 'https://portal.test/anmelden',
        version: {
          public_id: 'ver-1',
          version: 1,
          published_at: '2026-12-28T10:00:00Z',
          assets: [{ key: 'g/a.jpg', set: null, width: 200, height: 100 }],
        },
      },
    }

    vi.stubGlobal('fetch', vi.fn(async (url: string) => {
      if (String(url).includes('/guest/bestaetigung')) {
        return new Response(JSON.stringify({
          confirmed: true,
          name: null,
          email: 'anna@example.test',
          pass: 'signed-pass-1',
        }), { status: 200 })
      }
      return new Response(JSON.stringify(galleryPayload), { status: 200 })
    }))

    const resp = await container.renderToResponse(GalleryPage, {
      params: { prefix: 'meier', galleryId: 'feier' },
      request: new Request('https://bilder.example/meier/feier?bestaetigung=valid-token'),
      locals: { requestId: 'req-confirm' },
    })
    const html = await resp.text()
    expect(html).toContain('data-lb-comment-name')
    expect(html).toContain('anna@example.test')
    expect(html).not.toContain('Angreifer')
  })
})
