// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'

const inertiaMocks = vi.hoisted(() => ({
  patch: vi.fn(),
  post: vi.fn(),
  can: ['manage_settings'] as string[],
}))

vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')
  return {
    Link: { template: '<a :href="href"><slot /></a>', props: ['href'] },
    usePage: () => ({ props: { auth: { can: inertiaMocks.can } } }),
    router: {
      patch: inertiaMocks.patch,
      post: inertiaMocks.post,
    },
    useForm: (initial: Record<string, unknown>) => {
      const form = reactive({
        ...initial,
        errors: {} as Record<string, string>,
        processing: false,
        transform(fn: (d: Record<string, unknown>) => Record<string, unknown>) {
          ;(form as Record<string, unknown>)._transform = fn
          return form
        },
        patch(url: string, opts?: unknown) {
          const raw = Object.fromEntries(
            Object.entries(form).filter(([k]) => !['errors', 'processing', 'transform', 'patch', '_transform'].includes(k)),
          )
          const fn = (form as Record<string, unknown>)._transform as ((d: Record<string, unknown>) => Record<string, unknown>) | undefined
          inertiaMocks.patch(url, fn ? fn(raw) : raw, opts)
        },
      })
      return form
    },
  }
})

import Settings from './Settings.vue'

function makeGallery(overrides: Record<string, unknown> = {}) {
  return {
    id: 'g-1',
    title: 'Lena & Jonas',
    slug: 'lena-jonas',
    url: 'https://bilder.nordlicht.de/lena/lena-jonas',
    eventDate: '2026-09-19',
    viewPassword: 'herbstlicht',
    downloadPin: null,
    requiresVerifiedEmail: false,
    expiresAt: '2027-03-31',
    isExternal: false,
    externalUrl: null,
    externalPassword: null,
    info: null,
    offers: { downloads: true, lists: true, comments: false },
    permissions: {
      client: { favorites: true, comments: true, hide: true, share: true },
      guest: { favorites: true, comments: false, hide: false, share: true },
    },
    introEnabled: true,
    studioName: 'Nordlicht Fotografie',
    viewMode: 'none' as const,
    watermarkText: null,
    downloadRule: 'open' as const,
    downloadInvoiceId: null,
    downloadBlockedByPayment: false,
    downloadInvoiceOpenAmount: null,
    downloadSizes: ['original', 'web'] as ('original' | 'web')[],
    expiryReminder: true,
    status: 'published',
    isExpired: false,
    preset: { id: 'p-1', name: 'Hochzeit Klassik', deviations: ['download_rule'] },
    albumLimit: 30,
    invoices: [{ id: 'inv-1', number: 'RE-2026-21', status: 'open', openAmount: 64_000 }],
    followsPlan: false,
    listedOnHome: false,
    homePinned: false,
    homeBlocker: null,
    homeMode: 'overview' as const,
    categoryId: null,
    categories: [{ id: 'cat-1', name: 'Hochzeit' }],
    prerelease: false,
    canPublish: true,
    ...overrides,
  }
}

describe('Board 52 single-page gallery settings (819-D3 & Ida UX decision)', () => {
  let app: ReturnType<typeof createApp> | undefined

  const settle = () => new Promise((resolve) => setTimeout(resolve, 40))

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.clearAllMocks()
  })

  it('renders all 5 sections on one page, puts email verification under Download, shows preset deviation, and guards short PIN', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(Settings, {
      gallery: reactive(makeGallery()),
      siblings: [],
      settingsSection: 'zugang',
      hasPresets: true,
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    // All 5 sections exist on the single page
    for (const id of ['zugang', 'ansehen', 'download', 'erlaubt', 'ablauf']) {
      expect(root.querySelector(`#${id}`)).not.toBeNull()
    }

    // Ida's UX decision (29.12.2026): email verification sits inside #download, NOT #zugang
    expect(root.querySelector('#zugang #cb-email-gate')).toBeNull()
    expect(root.querySelector('#download #cb-email-gate')).not.toBeNull()

    // Preset summary shows name & 1 deviation (819-D3)
    const aside = root.querySelector('aside')!
    expect(aside.textContent).toContain('Hochzeit Klassik')
    expect(aside.textContent).toContain('1 Abweichung')
    expect(aside.textContent).toContain('Download')

    // Short PIN (<4 chars) shows inline warning and does not PATCH on blur
    const pinInput = root.querySelector<HTMLInputElement>('#gallery-download-pin')!
    pinInput.value = '123'
    pinInput.dispatchEvent(new Event('input'))
    await settle()
    expect(root.querySelector('#download')?.textContent).toContain('Zu kurz')

    pinInput.dispatchEvent(new Event('blur'))
    await settle()
    expect(inertiaMocks.patch).not.toHaveBeenCalled()
  })

  it.each([
    ['admin', ['manage_settings'], true],
    ['manager', ['manage_packages'], false],
    ['contributor', [], false],
    ['reader', [], false],
  ])('gates the /einstellungen/galerie-vorlagen#startseite link by manage_settings for %s (M1)', async (_role, can, expectsLink) => {
    inertiaMocks.can = can
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(Settings, {
      gallery: reactive(makeGallery({ listedOnHome: true, homeMode: 'none' })),
      siblings: [],
      settingsSection: 'zugang',
      hasPresets: true,
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const link = root.querySelector<HTMLAnchorElement>('a[href="/einstellungen/galerie-vorlagen#startseite"]')
    if (expectsLink) {
      expect(link).not.toBeNull()
    } else {
      expect(link).toBeNull()
      expect(root.querySelector('#zugang')?.textContent).toContain(de.galleryRecord.homeOff)
    }
  })
})
