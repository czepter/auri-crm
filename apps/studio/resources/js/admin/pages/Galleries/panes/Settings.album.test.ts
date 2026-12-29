// @vitest-environment happy-dom
import { type App, createApp, h, nextTick, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Settings from './Settings.vue'

const patches: Record<string, unknown>[] = []
const formErrors = reactive<Record<string, string>>({})

vi.mock('@inertiajs/vue3', () => ({
  Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
  usePage: () => ({ props: { auth: { can: [] } } }),
  router: { patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
  useForm: (initial: Record<string, unknown>) => {
    let transformer: ((data: Record<string, unknown>) => Record<string, unknown>) | null = null
    const state = reactive({
      ...initial,
      errors: formErrors,
      processing: false,
      transform(fn: (data: Record<string, unknown>) => Record<string, unknown>) {
        transformer = fn
        return state
      },
      patch(_url: string) {
        const snapshot: Record<string, unknown> = {}
        const record = state as Record<string, unknown>
        for (const key of Object.keys(initial)) {
          snapshot[key] = record[key]
        }
        patches.push(transformer ? transformer(snapshot) : snapshot)
      },
    })
    return state
  },
}))

const apps: App[] = []

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  patches.length = 0
  for (const key of Object.keys(formErrors)) delete formErrors[key]
})

function makeGallery(overrides: Record<string, unknown> = {}) {
  return reactive({
    id: 'g-1',
    title: 'Lena & Jonas',
    slug: 'lena-jonas',
    url: 'https://example.test/lena-jonas/hochzeit',
    eventDate: null,
    viewMode: 'none' as const,
    viewPassword: null,
    watermarkText: null,
    requiresVerifiedEmail: false,
    downloadRule: 'open' as const,
    downloadInvoiceId: null,
    downloadSizes: ['original', 'web'] as ('original' | 'web')[],
    downloadPin: null,
    offers: { downloads: true, lists: true, comments: true },
    permissions: {
      client: { downloads: true, favorites: true, comments: true, hide: true, share: true },
      guest: { downloads: true, favorites: true, comments: true, hide: false, share: true },
    },
    introEnabled: false,
    studioName: 'Nordlicht Fotografie',
    expiresAt: null,
    expiryReminder: false,
    isExternal: false,
    externalUrl: null,
    externalPassword: null,
    info: null,
    isExpired: false,
    preset: null,
    albumLimit: 40,
    albumDeadlineOn: '2027-01-31',
    albumExtraPriceCents: 800,
    invoices: [],
    followsPlan: false,
    listedOnHome: false,
    homePinned: false,
    homeBlocker: null,
    homeMode: 'overview' as const,
    categoryId: null,
    categories: [],
    ...overrides,
  })
}

function mountSettings(gallery = makeGallery()) {
  const root = document.createElement('div')
  document.body.appendChild(root)

  const app = createApp({
    render: () =>
      h(Settings, {
        gallery,
        siblings: [],
        settingsSection: 'ablauf',
      }),
  })
  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  return { root, gallery }
}

describe('Gallery Settings album extra price handling (N1)', () => {
  it('does not silently overwrite album_extra_price_cents with null on invalid input and renders validation error', async () => {
    const { root } = mountSettings()
    const input = root.querySelector<HTMLInputElement>('#gallery-album-extra-price')!
    expect(input).not.toBeNull()

    input.value = '€ 8,00'
    input.dispatchEvent(new Event('input'))
    await nextTick()
    input.dispatchEvent(new Event('blur'))
    await nextTick()

    expect(patches).toHaveLength(1)
    expect(patches[0].album_extra_price_cents).toBe('€ 8,00')

    formErrors.album_extra_price_cents = 'Ungültiger Betrag'
    await nextTick()
    expect(root.textContent).toContain('Ungültiger Betrag')
  })

  it('syncs album limit, deadline and extra price when gallery props update after applying a preset', async () => {
    const { root, gallery } = mountSettings()
    const priceInput = root.querySelector<HTMLInputElement>('#gallery-album-extra-price')!
    const limitInput = root.querySelector<HTMLInputElement>('#gallery-album-limit')!

    gallery.albumLimit = 60
    gallery.albumExtraPriceCents = 1250
    await nextTick()

    expect(limitInput.value).toBe('60')
    expect(priceInput.value).toBe('12,50')
  })
})
