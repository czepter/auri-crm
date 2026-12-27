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
})
