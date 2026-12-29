// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { COLOURS, FONTS } from '@/admin/lib/galleryDesign'

const inertiaMocks = vi.hoisted(() => ({
  patch: vi.fn(),
  post: vi.fn(),
  delete: vi.fn(),
  visit: vi.fn(),
  reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', async () => {
  const { reactive, computed } = await import('vue')
  return {
    Link: { template: '<a :href="href"><slot /></a>', props: ['href'] },
    usePage: () => ({ props: { brand: 'Nordlicht Fotografie', auth: { user: { role: 'admin' } } }, url: '/galerien/g-1/gestaltung' }),
    router: {
      patch: inertiaMocks.patch,
      post: inertiaMocks.post,
      delete: inertiaMocks.delete,
      visit: inertiaMocks.visit,
      reload: inertiaMocks.reload,
      on: () => () => {},
    },
    useForm: (initial: Record<string, unknown>) => {
      let base = JSON.parse(JSON.stringify(initial))
      const form = reactive({
        ...JSON.parse(JSON.stringify(initial)),
        errors: {} as Record<string, string>,
        processing: false,
        isDirty: false,
        defaults(next?: Record<string, unknown>) {
          if (next) base = JSON.parse(JSON.stringify(next))
          else base = JSON.parse(JSON.stringify(Object.fromEntries(Object.keys(base).map((k) => [k, (form as Record<string, unknown>)[k]]))))
          form.isDirty = false
          return form
        },
        reset() {
          for (const key of Object.keys(base)) {
            ;(form as Record<string, unknown>)[key] = JSON.parse(JSON.stringify(base[key]))
          }
          form.isDirty = false
        },
        transform(fn: (d: Record<string, unknown>) => Record<string, unknown>) {
          ;(form as Record<string, unknown>)._transform = fn
          return form
        },
        patch(url: string, opts?: { onSuccess?: () => void }) {
          const raw = Object.fromEntries(Object.keys(base).map((k) => [k, (form as Record<string, unknown>)[k]]))
          const fn = (form as Record<string, unknown>)._transform as ((d: Record<string, unknown>) => Record<string, unknown>) | undefined
          inertiaMocks.patch(url, fn ? fn(raw) : raw, opts)
          opts?.onSuccess?.()
        },
        post(url: string, opts?: { onSuccess?: () => void }) {
          const raw = Object.fromEntries(Object.keys(base).map((k) => [k, (form as Record<string, unknown>)[k]]))
          inertiaMocks.post(url, raw, opts)
          opts?.onSuccess?.()
        },
      })
      void computed
      return form
    },
  }
})

import GalleryPreview from '@/admin/components/gallery/GalleryPreview.vue'
import Record from './Record.vue'

function mountComponent(component: Parameters<typeof createApp>[0], props: Record<string, unknown>) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp(component, props)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.config.globalProperties.$page = { props: { brand: 'Nordlicht Fotografie', auth: { user: { role: 'admin' } } }, url: '/galerien/g-1/gestaltung' } as never
  app.mount(root)
  return { root, app }
}

describe('Board 53 gallery design preview & explicit save/reset (820-D3)', () => {
  let app: ReturnType<typeof createApp> | undefined
  const settle = () => new Promise((resolve) => setTimeout(resolve, 40))

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.clearAllMocks()
  })

  it('defaults GalleryPreview to phone mode and applies real gallery colour and font tokens live', async () => {
    const design = reactive({
      cover: 'zentriert',
      type: 'serif',
      colour: 'hell',
      size: 'mittel',
      spacing: 'eng',
      flow: 'zeilen',
    })

    const mounted = mountComponent(GalleryPreview, {
      design,
      offers: { downloads: true, lists: true, comments: false },
      title: 'Lena & Jonas',
      url: 'https://bilder.nordlicht-foto.de/lena-jonas',
    })
    app = mounted.app
    await settle()

    const phoneBtn = mounted.root.querySelector<HTMLButtonElement>('[data-device="phone"]')
    expect(phoneBtn?.getAttribute('aria-pressed')).toBe('true')

    const canvas = mounted.root.querySelector<HTMLElement>('[data-preview-canvas]')!
    expect(canvas.style.background.toLowerCase()).toBe('#ffffff')

    design.colour = 'dunkel'
    design.type = 'modern'
    await settle()

    expect(canvas.style.background.toLowerCase()).toBe('#0e0c0b')
    expect(COLOURS.dunkel.bg.toLowerCase()).toBe('#0e0c0b')
    const titleEl = mounted.root.querySelector<HTMLElement>('[data-preview-title]')!
    expect(titleEl.style.fontFamily).toContain('Avenir')
    expect(FONTS.modern.family).toContain('Avenir')
  })

  it('matches the real guest gallery layout on cover=rahmen, bar actions, asset count and split scroll cue (N2)', async () => {
    const design = reactive({
      cover: 'rahmen',
      type: 'serif',
      colour: 'hell',
      size: 'mittel',
      spacing: 'eng',
      flow: 'zeilen',
    })

    const mounted = mountComponent(GalleryPreview, {
      design,
      offers: { downloads: true, lists: true, comments: false },
      title: 'Lena & Jonas',
      url: 'https://bilder.nordlicht-foto.de/lena-jonas',
      assetCount: 42,
      canShare: false,
    })
    app = mounted.app
    await settle()

    const coverEl = mounted.root.querySelector<HTMLElement>('[data-preview-cover]')!
    expect(coverEl.className).toContain('m-4')
    const titleWrap = mounted.root.querySelector<HTMLElement>('[data-preview-cover-text]')!
    expect(titleWrap.className).not.toContain('border')

    // Real image count instead of hardcoded 128
    expect(mounted.root.textContent).toContain('42 Bilder')
    expect(mounted.root.textContent).not.toContain('128 Bilder')

    // Real guest gallery scroll cue & action bar: Diashow + Herunterladen, no Teilen when canShare=false, no fake Favoriten text
    expect(mounted.root.textContent).toContain('Bilder ansehen')
    const bar = mounted.root.querySelector<HTMLElement>('[data-preview-bar]')!
    expect(bar.textContent).toContain('Diashow')
    expect(bar.textContent).toContain('Herunterladen')
    expect(bar.textContent).not.toContain('Teilen')
    expect(bar.textContent).not.toContain('Favoriten')

    // Split cover also includes arrow SVG on scrollCue
    design.cover = 'geteilt'
    await settle()
    const splitCueSvg = mounted.root.querySelector('[data-preview-scroll-cue] svg')
    expect(splitCueSvg).not.toBeNull()
  })

  it('updates live phone preview on font and colour change without auto-PATCH, resets without server write, and saves explicitly (820-D3)', async () => {
    const mounted = mountComponent(Record, {
      gallery: {
        id: 'g-1',
        title: 'Lena & Jonas',
        slug: 'lena-jonas',
        url: 'https://bilder.nordlicht-foto.de/lena-jonas',
        signinUrl: null,
        guestImages: 12,
        eventDate: '2026-09-19',
        viewPassword: null,
        downloadPin: null,
        requiresVerifiedEmail: false,
        expiresAt: '2027-03-31',
        design: { cover: 'zentriert', type: 'serif', colour: 'hell', size: 'mittel', spacing: 'eng', flow: 'zeilen' },
        coverFocal: null,
        offers: { downloads: true, lists: true, comments: false },
        permissions: {
          client: { favorites: true, comments: true, hide: true, share: true },
          guest: { favorites: true, comments: false, hide: false, share: true },
        },
        introEnabled: false,
        studioName: 'Nordlicht Fotografie',
        viewMode: 'none',
        watermarkText: null,
        downloadRule: 'open',
        downloadInvoiceId: null,
        downloadSizes: ['original', 'web'],
        expiryReminder: false,
        albumLimit: null,
        invoices: [],
        followsPlan: false,
        deviates: false,
        withdrawn: false,
        prerelease: false,
        isExternal: false,
        externalUrl: null,
        externalPassword: null,
        info: null,
        canPublish: true,
        canDelete: true,
        copy: null,
        canMail: false,
        recipient: null,
        listedOnHome: false,
        homePinned: false,
        homeBlocker: null,
        homeMode: 'none',
        categoryId: null,
        categories: [],
      },
      presets: [],
      figures: { published: 1, assets: 12, expiresAt: '2027-03-31', marked: 0, downloaded: 0, viewed: 0 },
      sets: [{ id: 's-1', name: 'Trauung', count: 12, sortKey: 'taken_at', sortDir: 'asc', density: 'medium', access: 'guests', url: '' }],
      assets: [],
      nav: {
        cover: null,
        tabs: [
          { key: 'bilder', label: 'galleryRecord.tab.bilder', href: '/galerien/g-1/bilder', count: 12, countTo: null, children: [] },
          { key: 'gestaltung', label: 'galleryRecord.tab.gestaltung', href: '/galerien/g-1/gestaltung', count: null, countTo: null, children: [] },
          { key: 'einstellungen', label: 'galleryRecord.tab.einstellungen', href: '/galerien/g-1/einstellungen/zugang', count: null, countTo: null, children: [] },
          { key: 'aktivitaet', label: 'galleryRecord.tab.aktivitaet', href: '/galerien/g-1/aktivitaet', count: null, countTo: null, children: [] },
        ],
      },
      area: 'gestaltung',
      activeSetId: null,
      settingsSection: 'zugang',
    })
    app = mounted.app
    await settle()

    // No narrating phone-only subtitle on Gestaltung tab (N1) and real asset count in preview (N2)
    expect(mounted.root.textContent).not.toContain('Die Vorschau zeigt das Handy des Paars')
    expect(mounted.root.textContent).toContain('12 Bilder')
    expect(mounted.root.textContent).not.toContain('128 Bilder')

    // Select colour "Dunkel" and font "Sans"
    mounted.root.querySelector<HTMLButtonElement>('[aria-label="Dunkel"]')?.click()
    await settle()
    const sansBtn = [...mounted.root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Sans')
    sansBtn?.click()
    await settle()

    // No auto-PATCH on click!
    expect(inertiaMocks.patch).not.toHaveBeenCalled()

    // Live phone preview already shows Dunkel background
    const canvas = mounted.root.querySelector<HTMLElement>('[data-preview-canvas]')!
    expect(canvas.style.background.toLowerCase()).toBe('#0e0c0b')

    // Click Zurücksetzen -> restores Hell without server write
    const resetBtn = [...mounted.root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Zurücksetzen')
    expect(resetBtn).toBeDefined()
    resetBtn!.click()
    await settle()

    expect(inertiaMocks.patch).not.toHaveBeenCalled()
    expect(canvas.style.background.toLowerCase()).toBe('#ffffff')

    // Change again and click Speichern -> sends single PATCH
    mounted.root.querySelector<HTMLButtonElement>('[aria-label="Sand"]')?.click()
    await settle()
    const saveBtn = [...mounted.root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')
    expect(saveBtn).toBeDefined()
    saveBtn!.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledTimes(1)
    expect(inertiaMocks.patch.mock.calls[0]?.[0]).toBe('/galerien/g-1')
    expect(inertiaMocks.patch.mock.calls[0]?.[1]).toMatchObject({
      design: expect.objectContaining({ colour: 'sand' }),
    })
  })
})
