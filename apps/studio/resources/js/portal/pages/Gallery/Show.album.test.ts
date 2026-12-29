// @vitest-environment happy-dom
import { type App, createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), reload: vi.fn() },
  usePage: () => ({ url: '/galerien/g1', component: 'Gallery/Show', props: { portalBranding: { displayName: 'Studio' }, portalNav: { messaging: true } } }),
}))

const apps: App[] = []
const assets = ['a', 'b', 'c'].map((key) => ({ key, width: 300, height: 200, src: `/galerie-bilder/v1/${key}` }))

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
})

function mountPortal(album: Record<string, unknown>, locked = false, albumKeys: string[] = ['a', 'b', 'c']) {
  const root = document.createElement('div')
  document.body.appendChild(root)

  const app = createApp({
    render: () =>
      h(Show, {
        gallery: { id: 'g1', title: 'Lena & Jonas', date: null, venue: null, expiresAt: null, url: 'https://x.test/g' },
        project: { id: 'p1', name: 'Lena & Jonas' },
        unlocked: true,
        preview: false,
        design: { cover: 'zentriert', type: 'serif', colour: 'hell', size: 'mittel', spacing: 'normal', flow: 'zeilen' },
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
        lists: [
          { id: 'herz', listId: 'l-herz', name: null, keys: [], covers: [], changedAt: null },
          { id: 'album', listId: 'l-album', name: 'Album', keys: albumKeys, covers: albumKeys.length ? ['/galerie-bilder/v1/a'] : [], changedAt: null, locked },
        ],
        album: album as never,
        favorited: null,
        gates: null,
        guests: null,
      }),
  })

  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  return root
}

describe('Portal Gallery/Show album selection (AURIC-821)', () => {
  it('shows expired deadline hint without locking sending and displays surcharge', () => {
    const root = mountPortal({
      count: 44,
      limit: 40,
      status: 'draft',
      locked: false,
      deadlineOn: '2026-12-20',
      deadlinePassed: true,
      extraPriceCents: 800,
      extraCount: 4,
      surchargeCents: 3200,
      sentAt: null,
      acceptedAt: null,
      submittedNote: null,
    })

    expect(root.querySelector('[data-testid="album-deadline-expired"]')?.textContent?.trim()).toBe('Frist abgelaufen, du kannst noch senden')
    expect(root.querySelector('[data-testid="album-surcharge"]')?.textContent?.trim()).toMatch(/^\+4 Zusatzbilder, 32,00\s€$/)
    expect([...root.querySelectorAll('button')].some((b) => b.textContent?.trim() === 'Auswahl senden')).toBe(true)
  })

  it('omits surcharge hint when no extra price is configured (821-G1 Fall C)', () => {
    const root = mountPortal({
      count: 44,
      limit: 40,
      status: 'draft',
      locked: false,
      deadlineOn: null,
      deadlinePassed: false,
      extraPriceCents: null,
      extraCount: 4,
      surchargeCents: 0,
      sentAt: null,
      acceptedAt: null,
      submittedNote: null,
    })

    expect(root.querySelector('[data-testid="album-surcharge"]')).toBeNull()
  })

  it('shows locked read-only view with submitted note after sending', () => {
    const root = mountPortal({
      count: 44,
      limit: 40,
      status: 'sent',
      locked: true,
      deadlineOn: '2027-01-31',
      deadlinePassed: false,
      extraPriceCents: 800,
      extraCount: 4,
      surchargeCents: 3200,
      sentAt: '2026-12-28T19:00:00Z',
      acceptedAt: null,
      submittedNote: 'Bitte als Leineneinband',
    }, true)

    expect(root.querySelector('[data-testid="album-locked"]')?.textContent?.trim()).toBe('Liste gesperrt')
    expect(root.textContent).toContain('Bitte als Leineneinband')
    expect([...root.querySelectorAll('button')].some((b) => b.textContent?.trim() === 'Auswahl senden')).toBe(false)
  })

  it('M1 keeps the locked album notice visible even when a locked list has 0 keys in the current version', () => {
    const root = mountPortal({
      count: 0,
      limit: 40,
      status: 'sent',
      locked: true,
      deadlineOn: null,
      deadlinePassed: false,
      extraPriceCents: null,
      extraCount: 0,
      surchargeCents: 0,
      sentAt: '2026-12-28T19:00:00Z',
      acceptedAt: null,
      submittedNote: null,
    }, true, [])

    expect(root.querySelector('[data-testid="album-locked"]')?.textContent?.trim()).toBe('Liste gesperrt')
  })

  it('M4 disables locked album in grid tile popover and bulk list picker without firing posts', async () => {
    vi.mocked(router.post).mockClear()
    const root = mountPortal({
      count: 3,
      limit: 40,
      status: 'sent',
      locked: true,
      deadlineOn: null,
      deadlinePassed: false,
      extraPriceCents: null,
      extraCount: 0,
      surchargeCents: 0,
      sentAt: '2026-12-28T19:00:00Z',
      acceptedAt: null,
      submittedNote: null,
    }, true)

    // Open tile list popover
    const heartBtn = root.querySelector<HTMLButtonElement>('button[aria-haspopup="true"]')
    heartBtn?.click()
    await nextTick()
    const checkboxes = [...root.querySelectorAll<HTMLButtonElement>('[data-list-menu] [role="checkbox"]')]
    const albumCheckbox = checkboxes[1]
    expect(albumCheckbox).not.toBeNull()
    expect(albumCheckbox?.hasAttribute('disabled') || albumCheckbox?.getAttribute('data-disabled') !== null).toBe(true)
    albumCheckbox?.click()
    await nextTick()

    // Enter bulk select mode, select all, and open list picker
    const selectBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Auswählen')
    selectBtn?.click()
    await nextTick()
    const selectAllBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Alle')
    selectAllBtn?.click()
    await nextTick()
    const toListBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.includes('Zur Liste'))
    toListBtn?.click()
    await nextTick()
    const bulkAlbumBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Album')
    expect(bulkAlbumBtn?.disabled).toBe(true)
    bulkAlbumBtn?.click()
    await nextTick()

    expect(router.post).not.toHaveBeenCalled()
  })

  it('N2 pre-fills submittedNote when sending a reopened draft so re-sending without retyping preserves the note', async () => {
    vi.mocked(router.post).mockClear()
    const root = mountPortal({
      count: 3,
      limit: 40,
      status: 'draft',
      locked: false,
      deadlineOn: null,
      deadlinePassed: false,
      extraPriceCents: null,
      extraCount: 0,
      surchargeCents: 0,
      sentAt: null,
      acceptedAt: null,
      submittedNote: 'Bitte als Leineneinband',
    }, false)

    const sendTrigger = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Auswahl senden')
    sendTrigger?.click()
    await nextTick()
    await new Promise((r) => setTimeout(r, 10))
    await nextTick()

    const noteInput = document.body.querySelector<HTMLInputElement>('#album-submitted-note')
    expect(noteInput?.value).toBe('Bitte als Leineneinband')

    const confirmBtn = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.includes('3 Bilder senden'))
    confirmBtn?.click()
    await nextTick()

    expect(router.post).toHaveBeenCalledWith(
      '/galerien/g1/eure-auswahl/listen/album/senden',
      { submitted_note: 'Bitte als Leineneinband' },
      expect.any(Object),
    )
  })
})
