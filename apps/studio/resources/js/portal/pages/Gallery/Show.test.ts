// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { portalBranding: { displayName: 'Studio' } } }),
}))

const assets = ['a', 'b', 'c'].map((key) => ({ key, width: 300, height: 200, src: `/galerie-bilder/v1/${key}` }))

function mountShow(lists: { id: string; listId: string; name: string | null; keys: string[]; covers: string[]; changedAt: string }[] | null, extra: Record<string, unknown> = {}) {
  const root = document.createElement('div')
  document.body.appendChild(root)

  createApp({
    render: () =>
      h(Show, {
        gallery: { id: 'g1', title: 'Hochzeit', date: null, venue: null, expiresAt: null, url: 'https://x.test/g' },
        project: null,
        unlocked: true,
        design: { cover: 'zentriert', type: 'serif', colour: 'dunkel', size: 'mittel', spacing: 'normal', flow: 'zeilen' },
        coverImage: { key: null, focal: null },
        offers: { downloads: false, original: false, lists: true, comments: false, hide: false, share: false },
        intro: false,
        locked: false,
        downloadAfterPayment: false,
        payUrl: null,
        unbilled: null,
        openInvoice: null,
        setName: null,
        signinUrl: null,
        shareUrl: 'https://x.test/g',
        assets,
        hiddenAssets: [],
        lists,
        favorited: lists ? null : ['b'],
        gates: null,
        guests: null,
        ...extra,
      }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)

  return root
}

describe('Gallery/Show', () => {
  it('names every heart by its picture and reports whether it is pressed', () => {
    const root = mountShow(null)
    const hearts = [...root.querySelectorAll<HTMLButtonElement>('button[aria-pressed]')]

    expect(hearts.map((b) => b.getAttribute('aria-label'))).toEqual([
      'Bild 1 von 3 als Favorit markieren',
      'Bild 2 von 3 als Favorit markieren',
      'Bild 3 von 3 als Favorit markieren',
    ])
    expect(hearts.map((b) => b.getAttribute('aria-pressed'))).toEqual(['false', 'true', 'false'])
  })

  it('counts the whole gallery when a list strip opens a picture', async () => {
    const lists = [{ id: 'herz', listId: 'l1', name: null, keys: ['b'], covers: ['/galerie-bilder/v1/b'], changedAt: '2026-12-01T10:00:00Z' }]
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 404 })))
    const root = mountShow(lists)

    root.querySelector<HTMLButtonElement>('section button[type="button"] img')!.closest('button')!.click()
    await nextTick()

    expect(document.body.textContent).toContain('2 von 3')
  })

  it('links the open invoice from a banner that is a real link', () => {
    const root = mountShow(null, { payUrl: '/projekte/p1/zahlungen/r1', openInvoice: { amount: 329050, url: '/projekte/p1/zahlungen/r1' } })
    const banner = root.querySelector<HTMLAnchorElement>('[data-testid="invoice-banner"]')!

    expect(banner.tagName).toBe('A')
    expect(banner.getAttribute('href')).toBe('/projekte/p1/zahlungen/r1')
    expect(banner.textContent!.trim().replace(/\s/g, ' ')).toBe('Download nach Zahlung · Schlussrechnung offen · 3.290,50 € →')
  })

  it('draws no banner without an open invoice', () => {
    expect(mountShow(null).querySelector('[data-testid="invoice-banner"]')).toBeNull()
  })

  it('asks to sign in instead of promising pictures when every set is closed, and hints when some are', () => {
    const url = 'https://portal.test/anmelden?ziel=%2Fgalerien%2Fg1'
    const closed = mountShow(null, { assets: [], signinUrl: url })

    expect(closed.textContent).toContain('Melde dich an, um die Bilder zu sehen.')
    expect(closed.querySelector(`a[href="${url}"]`)!.textContent!.trim()).toBe('Anmelden')
    expect(closed.textContent).not.toContain('Die Bilder folgen')
    expect(closed.textContent).not.toContain('Alle')

    const partial = mountShow(null, { signinUrl: url })

    expect(partial.textContent).toContain('Weitere Bilder siehst du nach der Anmeldung.')
    expect(partial.textContent).not.toContain('Melde dich an')
    expect(mountShow(null).textContent).not.toContain('Anmeldung')
  })
})
