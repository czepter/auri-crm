// @vitest-environment happy-dom
import { type App, createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { portalBranding: { displayName: 'Studio' } } }),
}))

const apps: App[] = []

const assets = ['a', 'b', 'c'].map((key) => ({ key, width: 300, height: 200, src: `/galerie-bilder/v1/${key}`, private: key === 'c' }))

function mountShow(lists: { id: string; listId: string; name: string | null; keys: string[]; covers: string[]; changedAt: string }[] | null, extra: Record<string, unknown> = {}) {
  const root = document.createElement('div')
  document.body.appendChild(root)

  const app = createApp({
    render: () =>
      h(Show, {
        gallery: { id: 'g1', title: 'Hochzeit', date: null, venue: null, expiresAt: null, url: 'https://x.test/g' },
        project: null,
        unlocked: true,
        preview: false,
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
        album: null,
        favorited: lists ? null : ['b'],
        gates: null,
        guests: null,
        ...extra,
      }),
  })
  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)

  return root
}

describe('Gallery/Show', () => {
  beforeEach(() => {
    // Apps left mounted keep their slideshow timers and render into the next test's body.
    apps.splice(0).forEach((app) => app.unmount())
    document.body.innerHTML = ''
  })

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

  it('plays the grid from its first picture', async () => {
    const root = mountShow(null)
    const play = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Diashow')!
    play.click()
    await nextTick()

    expect(document.body.querySelector('[role="dialog"][aria-label="Diashow"]')).not.toBeNull()
    expect(document.body.querySelector('[aria-live="polite"]')!.textContent).toBe('Hochzeit · Bild 1 von 3')
  })

  it('returns to the single view on the last shown picture', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 404 })))
    const root = mountShow(null)
    root.querySelector<HTMLElement>('[data-key="b"]')!.click()
    await nextTick()

    const start = [...document.body.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent?.trim() === 'Diashow')!
    ;(start as HTMLButtonElement).click()
    await nextTick()
    await nextTick()

    const end = [...document.body.querySelectorAll<HTMLButtonElement>('[aria-label="Diashow"] button')].find((b) => b.textContent?.trim() === 'Beenden')!
    end.click()

    await vi.waitFor(() => {
      expect(document.body.querySelector('[role="dialog"][aria-label="Diashow"]')).toBeNull()
      expect(document.body.textContent).toContain('Bild 2 von 3')
    })
  })

  it('presses Favorit only for the heart, not for a named list', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 404 })))
    const lists = [
      { id: 'herz', listId: 'l1', name: null, keys: ['b'], covers: [], changedAt: '2026-12-01T10:00:00Z' },
      { id: 'l2', listId: 'l2', name: 'Eltern', keys: ['a'], covers: [], changedAt: '2026-12-01T10:00:00Z' },
    ]
    const root = mountShow(lists)
    root.querySelector<HTMLElement>('[data-key="a"]')!.click()
    await nextTick()

    const favorite = [...root.querySelectorAll('[role="dialog"] button[aria-pressed]')].find((b) => b.textContent?.trim() === 'Favorit')!

    expect(favorite.getAttribute('aria-pressed')).toBe('false')
  })

  it('links the open invoice from a banner that is a real link', () => {
    const root = mountShow(null, { payUrl: '/projekte/p1/zahlungen/r1', openInvoice: { amount: 329050, url: '/projekte/p1/zahlungen/r1' } })
    const banner = root.querySelector<HTMLAnchorElement>('[data-testid="invoice-banner"]')!

    expect(banner.tagName).toBe('A')
    expect(banner.getAttribute('href')).toBe('/projekte/p1/zahlungen/r1')
    expect(banner.textContent!.trim().replace(/\s/g, ' ')).toBe('Download nach Zahlung · Schlussrechnung offen · 3.290,50 € →')
  })

  it('labels a private picture and offers the filter only to those who have one', () => {
    const root = mountShow(null)

    expect(root.querySelectorAll('.sr-only')).toHaveLength(1)
    expect(root.querySelector('.sr-only')!.textContent).toBe('privat')
    expect(root.textContent).toContain('Privat')
  })

  it('says how many pictures guests see and links the preview', () => {
    const lists = [{ id: 'herz', listId: 'l1', name: null, keys: [], covers: [], changedAt: '2026-12-01T10:00:00Z' }]
    const root = mountShow(lists, { guests: { views: 0, comments: 0, visible: 2, total: 3 } })

    expect(root.textContent).toContain('Gäste sehen 2 von 3 Bildern')
    expect(root.querySelector<HTMLAnchorElement>('a[href$="?vorschau=gaeste"]')).not.toBeNull()
  })

  it('counts visits and comments, and no marks', () => {
    const lists = [{ id: 'herz', listId: 'l1', name: null, keys: ['b'], covers: [], changedAt: '2026-12-01T10:00:00Z' }]
    const root = mountShow(lists, { guests: { views: 1, comments: 2, visible: 3, total: 3 } })

    expect(root.textContent).toContain('1 Aufruf · 2 Kommentare')
    expect(root.textContent).not.toContain('markiert')
  })

  it.each([
    ['confirms', true, 'Favorit entfernt', 'true'],
    ['reports a failed', false, 'Favorit nicht entfernt', 'true'],
  ])('%s removal of a client heart and shows the stored state', async (_, ok, note, pressed) => {
    vi.spyOn(router, 'post').mockImplementation((_url, _data, options) => {
      if (ok) options?.onSuccess?.({} as never)
      options?.onFinish?.({} as never)
    })
    const lists = [{ id: 'herz', listId: 'l1', name: null, keys: ['b'], covers: [], changedAt: '2026-12-01T10:00:00Z' }]
    const root = mountShow(lists)
    root.querySelector<HTMLButtonElement>('button[aria-label="Bild 2 von 3 als Favorit markieren"]')!.click()
    await nextTick()

    expect(router.post).toHaveBeenCalledWith('/galerien/g1/eure-auswahl/listen/herz/bild', { key: 'b' }, expect.anything())
    expect(root.querySelector('[role="status"] p')?.textContent?.trim()).toBe(note)
    expect(root.querySelector('button[aria-label="Bild 2 von 3 als Favorit markieren"]')!.getAttribute('aria-pressed')).toBe(pressed)
  })

  it('reports a failed guest removal and keeps the heart', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('', { status: 500 })))
    const root = mountShow(null)
    root.querySelector<HTMLButtonElement>('button[aria-label="Bild 2 von 3 als Favorit markieren"]')!.click()

    await vi.waitFor(() => expect(root.querySelector('[role="status"] p')?.textContent?.trim()).toBe('Favorit nicht entfernt'))
    expect(root.querySelector('button[aria-label="Bild 2 von 3 als Favorit markieren"]')!.getAttribute('aria-pressed')).toBe('true')
  })

  describe('several pictures at once', () => {
    const heartList = (keys: string[]) => ({ id: 'herz', listId: 'l1', name: null, keys, covers: [], changedAt: '2026-12-01T10:00:00Z' })
    const named = { id: 'l2', listId: 'l2', name: 'Eltern', keys: [], covers: [], changedAt: '2026-12-01T10:00:00Z' }
    const button = (root: HTMLElement, text: string) => [...root.querySelectorAll<HTMLButtonElement>('button')].find((b) => b.textContent?.trim() === text)!
    const message = (root: HTMLElement) => root.querySelector('[role="status"] p')?.textContent?.trim()
    const sent = (fetchMock: ReturnType<typeof vi.fn>) => fetchMock.mock.calls.map(([, init]) => JSON.parse(init.body))

    /** The list route answering per key: a status, or a connection that drops. */
    function answers(failing: Record<string, number | 'network'>) {
      const fetchMock = vi.fn(async (_url: string, init: RequestInit) => {
        const { key, on } = JSON.parse(init.body as string)
        if (failing[key] === 'network') throw new TypeError('Failed to fetch')
        return new Response(JSON.stringify({ on }), { status: (failing[key] as number | undefined) ?? 200 })
      })
      vi.stubGlobal('fetch', fetchMock)
      return fetchMock
    }

    async function choose(root: HTMLElement, at: number[]) {
      button(root, 'Auswählen').click()
      await nextTick()
      for (const n of at) root.querySelector<HTMLElement>(`[aria-label="Bild ${n} von 3 auswählen"]`)!.click()
      await nextTick()
    }

    beforeEach(() => {
      vi.restoreAllMocks()
      vi.spyOn(router, 'reload').mockImplementation(() => {})
      vi.spyOn(router, 'post').mockImplementation(() => {})
    })

    it.each([
      ['setting', [], { a: 500 }, 'Nicht alle Favoriten gespeichert. Versuch es noch einmal.'],
      ['setting', [], { a: 409, b: 'network' }, 'Favoriten nicht gespeichert. Versuch es noch einmal.'],
      ['removing', ['a', 'b'], { b: 422 }, 'Nicht alle Favoriten entfernt. Versuch es noch einmal.'],
      ['removing', ['a', 'b'], { a: 500, b: 500 }, 'Favoriten nicht entfernt. Versuch es noch einmal.'],
    ] as const)('says when %s favourites fails and keeps the selection', async (_, hearts, failing, text) => {
      answers(failing)
      const root = mountShow([heartList([...hearts])])
      await choose(root, [1, 2])

      button(root, 'Favorit').click()

      await vi.waitFor(() => expect(message(root)).toBe(text))
      expect(root.textContent).toContain('2 ausgewählt')
      expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['lists', 'album'] }))
    })

    it('finishes removing on a second attempt instead of setting the removed hearts again', async () => {
      const fetchMock = answers({ b: 500 })
      const root = mountShow([heartList(['a', 'b'])])
      await choose(root, [1, 2])

      button(root, 'Favorit').click()
      await vi.waitFor(() => expect(message(root)).toBe('Nicht alle Favoriten entfernt. Versuch es noch einmal.'))
      answers({})
      button(root, 'Favorit').click()

      await vi.waitFor(() => expect(message(root)).toBe('Favorit entfernt'))
      expect(sent(fetchMock)).toEqual([{ key: 'a', on: false }, { key: 'b', on: false }])
      expect(root.textContent).not.toContain('2 ausgewählt')
    })

    it('starts nothing on a second tap while the first runs', async () => {
      let release!: () => void
      const held = new Promise<void>((resolve) => (release = resolve))
      const fetchMock = vi.fn(async () => (await held, new Response('{}', { status: 200 })))
      vi.stubGlobal('fetch', fetchMock)
      const root = mountShow([heartList([]), named])
      await choose(root, [1])

      button(root, 'Favorit').click()
      button(root, 'Favorit').click()
      button(root, 'Zur Liste').click()
      await nextTick()
      button(root, 'Eltern').click()
      button(root, 'Privat').click()
      release()

      await vi.waitFor(() => expect(message(root)).toBe('Favorit gespeichert'))
      expect(fetchMock).toHaveBeenCalledTimes(1)
    })

    it.each([
      [{ a: 500 }, 'Nicht alle Bilder zur Liste hinzugefügt. Versuch es noch einmal.'],
      [{ a: 500, b: 'network' }, 'Bilder nicht zur Liste hinzugefügt. Versuch es noch einmal.'],
    ] as const)('says when adding to a list fails and keeps the selection', async (failing, text) => {
      const fetchMock = answers(failing)
      const root = mountShow([heartList([]), named])
      await choose(root, [1, 2])

      button(root, 'Zur Liste').click()
      await nextTick()
      button(root, 'Eltern').click()

      await vi.waitFor(() => expect(message(root)).toBe(text))
      expect(root.textContent).toContain('2 ausgewählt')
      expect(sent(fetchMock)).toEqual([{ key: 'a', on: true }, { key: 'b', on: true }])
    })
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
