// @vitest-environment happy-dom
import { type App, createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ url: '/galerien/g1', component: 'Gallery/Show', props: { portalBranding: { displayName: 'Studio' }, portalNav: { messaging: true } } }),
}))

const apps: App[] = []
const assets = ['a', 'b', 'c'].map((key) => ({ key, width: 300, height: 200, src: `/galerie-bilder/v1/${key}` }))

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
})

function mountPortal(album: Record<string, unknown>, locked = false) {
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
          { id: 'album', listId: 'l-album', name: 'Album', keys: ['a', 'b', 'c'], covers: ['/galerie-bilder/v1/a'], changedAt: null, locked },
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
})
