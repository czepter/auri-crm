// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { formatPresetSets, parsePresetSets } from '@/admin/lib/galleryPreset'

const inertiaMocks = vi.hoisted(() => ({
  patch: vi.fn(),
  post: vi.fn(),
  delete: vi.fn(),
}))

vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')
  return {
    Link: { template: '<a :href="href"><slot /></a>', props: ['href'] },
    usePage: () => ({ props: { brand: 'Nordlicht Fotografie', auth: { user: { role: 'admin' } } }, url: '/einstellungen/galerie-vorlagen' }),
    router: {
      patch: inertiaMocks.patch,
      post: inertiaMocks.post,
      delete: inertiaMocks.delete,
      on: () => () => {},
    },
    useForm: (initial: Record<string, unknown>) => {
      let base = JSON.parse(JSON.stringify(initial))
      const form = reactive({
        ...JSON.parse(JSON.stringify(initial)),
        errors: {} as Record<string, string>,
        processing: false,
        defaults(next?: Record<string, unknown>) {
          if (next) base = JSON.parse(JSON.stringify(next))
          return form
        },
        reset() {
          for (const key of Object.keys(base)) {
            ;(form as Record<string, unknown>)[key] = JSON.parse(JSON.stringify(base[key]))
          }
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
        post(url: string, opts?: { onSuccess?: () => void; onFinish?: () => void }) {
          const raw = Object.fromEntries(Object.keys(base).map((k) => [k, (form as Record<string, unknown>)[k]]))
          inertiaMocks.post(url, raw, opts)
          opts?.onSuccess?.()
          opts?.onFinish?.()
        },
      })
      return form
    },
  }
})

import GalleryPresets from './GalleryPresets.vue'

function makeSettings(overrides: Record<string, unknown> = {}) {
  return {
    id: 's-1',
    expiryDays: 90,
    downloadRule: 'open',
    listsEnabled: true,
    commentsEnabled: false,
    design: { cover: 'zentriert', type: 'serif', colour: 'hell', size: 'mittel', spacing: 'eng', flow: 'zeilen' },
    homeMode: 'none',
    homeRedirectUrl: null,
    homeNoindex: true,
    watermarkText: '© Nordlicht Fotografie',
    watermarkPosition: 'bottom_right',
    hasWatermarkLogo: false,
    hasCustomWatermarkLogo: false,
    watermarkLogoUrl: null,
    ...overrides,
  }
}

function makePreset(overrides: Record<string, unknown> = {}) {
  return {
    id: 'p-1',
    name: 'Hochzeit Klassik',
    design: { cover: 'zentriert', type: 'serif', colour: 'hell', size: 'mittel', spacing: 'eng', flow: 'zeilen' },
    expiryMode: 'days',
    expiryDays: 180,
    downloadsEnabled: true,
    listsEnabled: true,
    commentsEnabled: true,
    isDefault: true,
    sets: [
      { name: 'Highlights', access: 'guests' },
      { name: 'Trauung', access: 'internal' },
    ],
    viewMode: 'text',
    watermarkText: null,
    downloadRule: 'after_payment',
    downloadSizes: ['original', 'web'],
    permissions: {
      client: { favorites: true, comments: true, hide: true, share: true },
      guest: { favorites: true, comments: false, hide: false, share: true },
    },
    introEnabled: false,
    expiryReminder: true,
    mailTemplateFamilyId: null,
    ...overrides,
  }
}

describe('Board 56 standalone gallery presets page', () => {
  let app: ReturnType<typeof createApp> | undefined
  const settle = () => new Promise((resolve) => setTimeout(resolve, 40))

  function mountPage(overrides: { settings?: Record<string, unknown>; presets?: Record<string, unknown>[] } = {}) {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(GalleryPresets, {
      settings: makeSettings(overrides.settings),
      presets: overrides.presets ?? [makePreset()],
      galleryHost: 'bilder.nordlicht-foto.de',
      studioName: 'Nordlicht Fotografie',
      selectedPresetId: null,
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.config.globalProperties.$page = { props: { brand: 'Nordlicht Fotografie', auth: { user: { role: 'admin' }, can: ['manage_settings'] } }, url: '/einstellungen/galerie-vorlagen' } as never
    app.mount(root)
    return root
  }

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.clearAllMocks()
  })

  it('parses comma-separated preset sets while preserving existing access modes', () => {
    const existing = [
      { name: 'Highlights', access: 'guests' as const },
      { name: 'Trauung', access: 'internal' as const },
    ]
    expect(formatPresetSets(existing)).toBe('Highlights, Trauung')
    expect(parsePresetSets('Highlights, Feier, highlights, ', existing)).toEqual([
      { name: 'Highlights', access: 'guests' },
      { name: 'Feier', access: 'internal' },
    ])
  })

  it('renders presets, watermark and home sections with read-only host and without empty-state prose (N1)', async () => {
    const root = mountPage()
    await settle()

    expect(root.querySelector('#vorlage')).not.toBeNull()
    expect(root.querySelector('#wasserzeichen')).not.toBeNull()
    expect(root.querySelector('#startseite')).not.toBeNull()

    expect(root.querySelector('#wasserzeichen')?.textContent).not.toContain('Noch kein Logo')
    expect(root.querySelector('#startseite')?.textContent).toContain('bilder.nordlicht-foto.de')
    expect(root.querySelector('#startseite input[type="text"]')).toBeNull()

    const wmInput = root.querySelector<HTMLInputElement>('#watermark-text')!
    wmInput.value = '© Studio Neu'
    wmInput.dispatchEvent(new Event('input'))
    await settle()

    const saveBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')
    saveBtn!.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledWith(
      '/einstellungen/galerien',
      expect.objectContaining({
        gallery_watermark_text: '© Studio Neu',
        gallery_watermark_position: 'bottom_right',
      }),
      expect.any(Object),
    )
  })

  it('preserves gallery_home_mode=redirect when saving watermark settings and when toggling overview on and off (H3)', async () => {
    const root = mountPage({
      settings: {
        homeMode: 'redirect',
        homeRedirectUrl: 'https://example.org/galerien',
      },
    })
    await settle()

    const wmInput = root.querySelector<HTMLInputElement>('#watermark-text')!
    wmInput.value = '© Redirect Studio'
    wmInput.dispatchEvent(new Event('input'))
    await settle()

    const saveBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')!
    saveBtn.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledTimes(1)
    const payload = inertiaMocks.patch.mock.calls[0]?.[1] as Record<string, unknown>
    expect(payload).toMatchObject({ gallery_watermark_text: '© Redirect Studio' })
    expect(payload).not.toHaveProperty('gallery_home_mode')

    // Toggling overview checkbox on then off must NOT overwrite redirect with none
    vi.clearAllMocks()
    const homeCheckbox = root.querySelector<HTMLButtonElement>('#cb-home-overview')!
    homeCheckbox.click()
    await settle()
    homeCheckbox.click()
    await settle()

    expect(saveBtn.disabled).toBe(true)
  })

  it('toggles gallery_home_mode between none and overview when explicitly changed (H3)', async () => {
    const rootNone = mountPage({ settings: { homeMode: 'none' } })
    await settle()
    rootNone.querySelector<HTMLButtonElement>('#cb-home-overview')!.click()
    await settle()
    const saveNone = [...rootNone.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')!
    saveNone.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledWith(
      '/einstellungen/galerien',
      expect.objectContaining({ gallery_home_mode: 'overview' }),
      expect.any(Object),
    )

    app?.unmount()
    document.body.innerHTML = ''
    vi.clearAllMocks()

    const rootOverview = mountPage({ settings: { homeMode: 'overview' } })
    await settle()
    rootOverview.querySelector<HTMLButtonElement>('#cb-home-overview')!.click()
    await settle()
    const saveOverview = [...rootOverview.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')!
    saveOverview.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledWith(
      '/einstellungen/galerien',
      expect.objectContaining({ gallery_home_mode: 'none' }),
      expect.any(Object),
    )
  })

  it('hides remove-logo action when using inherited studio logo fallback (H2)', async () => {
    const root = mountPage({
      settings: {
        hasWatermarkLogo: true,
        hasCustomWatermarkLogo: false,
        watermarkLogoUrl: '/einstellungen/galerien/wasserzeichen-logo?v=abc123',
      },
    })
    await settle()

    expect(root.querySelector('#wasserzeichen img')?.getAttribute('src')).toBe('/einstellungen/galerien/wasserzeichen-logo?v=abc123')
    const buttons = [...root.querySelectorAll('#wasserzeichen button')].map((b) => b.textContent?.trim())
    expect(buttons).toContain('Logo ersetzen')
    expect(buttons).not.toContain('Logo entfernen')
  })

  it('preserves untouched null inheritance fields on existing presets when saving a rename (M3)', async () => {
    const root = mountPage({
      presets: [
        makePreset({
          id: 'p-null',
          name: 'Porträt',
          design: null,
          viewMode: null,
          downloadRule: null,
          downloadSizes: null,
          permissions: null,
          introEnabled: null,
          expiryReminder: null,
          sets: null,
          expiryMode: 'inherit',
          expiryDays: null,
        }),
      ],
    })
    await settle()

    const nameInput = root.querySelector<HTMLInputElement>('#preset-name')!
    nameInput.value = 'Porträt 2026'
    nameInput.dispatchEvent(new Event('input'))
    await settle()

    const saveBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')!
    saveBtn.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledWith(
      '/einstellungen/galerie-vorlagen/p-null',
      expect.objectContaining({
        name: 'Porträt 2026',
        design: null,
        view_mode: null,
        download_rule: null,
        download_sizes: null,
        permissions: null,
        intro_enabled: null,
        expiry_reminder: null,
      }),
      expect.any(Object),
    )
  })

  it('allows setting guest visibility on newly added preset sets (M3)', async () => {
    const root = mountPage({
      presets: [makePreset({ sets: [{ name: 'Highlights', access: 'guests' }] })],
    })
    await settle()

    const setsInput = root.querySelector<HTMLInputElement>('#preset-sets')!
    setsInput.value = 'Highlights, Feier'
    setsInput.dispatchEvent(new Event('input'))
    await settle()

    const feierToggle = root.querySelector<HTMLButtonElement>('[data-set-access="Feier"]')
    expect(feierToggle).not.toBeNull()
    feierToggle!.click()
    await settle()

    const saveBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Speichern')!
    saveBtn.click()
    await settle()

    expect(inertiaMocks.patch).toHaveBeenCalledWith(
      '/einstellungen/galerie-vorlagen/p-1',
      expect.objectContaining({
        sets: [
          { name: 'Highlights', access: 'guests' },
          { name: 'Feier', access: 'guests' },
        ],
      }),
      expect.any(Object),
    )
  })

  it('selects the newly created preset by id diff when existing presets sort after it (N-Neu-1)', async () => {
    const presets = reactive([
      makePreset({ id: 'p-1', name: 'Hochzeit', isDefault: true }),
      makePreset({ id: 'p-2', name: 'Porträt', isDefault: false }),
      makePreset({ id: 'p-3', name: 'Zweite', isDefault: false }),
    ])

    inertiaMocks.post.mockImplementationOnce((_url: string, data: { name: string }, opts?: { onSuccess?: () => void }) => {
      presets.push(makePreset({ id: 'p-new', name: data.name, isDefault: false }))
      presets.sort((a, b) => a.name.localeCompare(b.name, 'de'))
      opts?.onSuccess?.()
    })

    const root = mountPage({ presets })
    await settle()

    const addBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.includes('Neue Vorlage'))!
    addBtn.click()
    await settle()

    expect(root.querySelector('#vorlage h2')?.textContent?.trim()).toBe(de.galleryPresets.untitled)
    expect(root.querySelector<HTMLInputElement>('#preset-name')?.value).toBe(de.galleryPresets.untitled)
  })
})
