// @vitest-environment happy-dom
import { createApp, h, type App } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import GalleryHead, { type HeadAction } from '@/admin/components/gallery/GalleryHead.vue'
import Selection, { type AlbumSelectionData } from './Selection.vue'

vi.mock('@inertiajs/vue3', () => ({
  Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
  router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), visit: vi.fn() },
  usePage: () => ({ props: { help: [] } }),
}))

const apps: App[] = []

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
})

function selection(overrides: Partial<NonNullable<AlbumSelectionData['list']>> = {}): AlbumSelectionData {
  return {
    limit: 40,
    deadlineOn: '2027-01-31',
    deadlinePassed: false,
    extraPriceCents: 800,
    reminderAfterDays: 7,
    reminderSentAt: null,
    list: {
      id: 'lst-1',
      status: 'sent',
      locked: true,
      count: 44,
      extraCount: 4,
      surchargeCents: 3200,
      sentAt: '2026-12-27T18:00:00Z',
      sentBy: 'Lena & Jonas',
      acceptedAt: null,
      acceptedBy: null,
      submittedNote: 'Bitte mit Leineneinband',
      commentCount: 1,
      filenamesUrl: '/galerien/g-1/listen/lst-1/dateinamen.txt',
      downloadUrl: '/galerien/g-1/listen/lst-1/download',
      acceptUrl: '/galerien/g-1/listen/lst-1/uebernehmen',
      reopenUrl: '/galerien/g-1/listen/lst-1/freigeben',
      zipBuild: {
        id: 'zip-1',
        status: 'ready',
        parts: [{ number: 1, bytes: 12_000_000, url: '/galerien/g-1/listen/lst-1/download/part-1' }],
      },
      items: [
        { key: 'k1', filename: 'IMG_2140.jpg', src: '/galerien/g-1/bilder/a1/vorschau', comments: [] },
        {
          key: 'k2',
          filename: 'IMG_2157.jpg',
          src: '/galerien/g-1/bilder/a2/vorschau',
          comments: [{ author: 'Lena', body: 'Bitte etwas heller' }],
        },
      ],
      ...overrides,
    },
  }
}

function mountHead(albumSelection: AlbumSelectionData, onAction = vi.fn<(name: HeadAction) => void>()) {
  const root = document.createElement('div')
  document.body.appendChild(root)

  const app = createApp({
    render: () =>
      h(GalleryHead, {
        gallery: {
          id: 'g-1',
          title: 'Lena & Jonas',
          prerelease: false,
          isExternal: false,
          canPublish: true,
          canDelete: true,
          copy: null,
        },
        area: 'auswahl',
        state: { deviates: false, withdrawn: false, published: 1, assets: 412 },
        expiresAt: '2027-03-31',
        publishable: false,
        withdrawable: true,
        hasPresets: false,
        albumSelection,
        status: null,
        onAction,
      }),
  })

  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  return { root, onAction }
}

describe('Board 55 Selection header & pane (AURIC-821)', () => {
  it('shows Auswahl wieder öffnen only when locked (sent or accepted), never for draft', () => {
    const sent = mountHead(selection({ status: 'sent', locked: true }))
    const sentButtons = [...sent.root.querySelectorAll('button')].map((b) => b.textContent?.trim())
    expect(sentButtons).toContain('Auswahl wieder öffnen')
    expect(sentButtons).toContain('Als erledigt markieren')
    expect(sentButtons.some((text) => text?.includes('Dateinamen kopieren'))).toBe(true)
    expect(sentButtons).toContain('Auswahl herunterladen')
    expect(sent.root.textContent).toMatch(/\+4 Zusatzbilder, 32,00\s€/)
    expect(sent.root.textContent).not.toContain('Rechnung erstellen')

    const accepted = mountHead(selection({ status: 'accepted', locked: true, acceptedAt: '2026-12-28T10:00:00Z' }))
    const acceptedButtons = [...accepted.root.querySelectorAll('button')].map((b) => b.textContent?.trim())
    expect(acceptedButtons).toContain('Auswahl wieder öffnen')
    expect(acceptedButtons).not.toContain('Als erledigt markieren')

    const draft = mountHead(selection({ status: 'draft', locked: false, sentAt: null }))
    const draftButtons = [...draft.root.querySelectorAll('button')].map((b) => b.textContent?.trim())
    expect(draftButtons).not.toContain('Auswahl wieder öffnen')
    expect(draftButtons).not.toContain('Als erledigt markieren')
  })

  it('renders selected filenames, couple comments, submitted note and export links', () => {
    const root = document.createElement('div')
    document.body.appendChild(root)

    const app = createApp({
      render: () => h(Selection, { galleryId: 'g-1', selection: selection() }),
    })
    apps.push(app)
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)

    expect(root.textContent).toContain('Bitte mit Leineneinband')
    expect(root.textContent).toContain('IMG_2140.jpg')
    expect(root.textContent).toContain('IMG_2157.jpg')
    expect(root.textContent).toContain('„Bitte etwas heller“')
    expect(root.querySelector('a[href="/galerien/g-1/listen/lst-1/dateinamen.txt"]')).not.toBeNull()
    expect(root.querySelector('a[href="/galerien/g-1/listen/lst-1/download/part-1"]')).not.toBeNull()
  })

  it('M1 keeps Auswahl wieder öffnen visible when a locked album list has 0 images in the current version', () => {
    const emptyLocked = mountHead(selection({ status: 'sent', locked: true, count: 0, items: [] }))
    const buttons = [...emptyLocked.root.querySelectorAll('button')].map((b) => b.textContent?.trim())
    expect(buttons).toContain('Auswahl wieder öffnen')
  })

  it('R3-M1 shows neutral sentOn text without sender name when sentBy is null after DSGVO erasure', () => {
    const erasedSender = mountHead(selection({ status: 'sent', locked: true, sentBy: null }))
    expect(erasedSender.root.textContent).toContain('Gesendet am')
    expect(erasedSender.root.textContent).not.toContain('Gesendet von')
  })
})
