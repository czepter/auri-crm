// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'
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

describe('Board 56 standalone gallery presets page', () => {
  let app: ReturnType<typeof createApp> | undefined
  const settle = () => new Promise((resolve) => setTimeout(resolve, 40))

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

  it('renders presets, watermark and home sections with read-only host and no-logo hint', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(GalleryPresets, {
      settings: {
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
        watermarkLogoUrl: null,
      },
      presets: [
        {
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
        },
      ],
      mailTemplates: [],
      galleryHost: 'bilder.nordlicht-foto.de',
      studioName: 'Nordlicht Fotografie',
      selectedPresetId: null,
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.config.globalProperties.$page = { props: { brand: 'Nordlicht Fotografie', auth: { user: { role: 'admin' } } }, url: '/einstellungen/galerie-vorlagen' } as never
    app.mount(root)
    await settle()

    expect(root.querySelector('#vorlage')).not.toBeNull()
    expect(root.querySelector('#wasserzeichen')).not.toBeNull()
    expect(root.querySelector('#startseite')).not.toBeNull()

    // No-logo hint is visible when no watermark logo is uploaded
    expect(root.querySelector('#wasserzeichen')?.textContent).toContain('Noch kein Logo')

    // Studio-Startseite host is displayed read-only (no fake editable input)
    expect(root.querySelector('#startseite')?.textContent).toContain('bilder.nordlicht-foto.de')
    expect(root.querySelector('#startseite input[type="text"]')).toBeNull()

    // Updating watermark text and clicking Speichern patches /einstellungen/galerien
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
})
