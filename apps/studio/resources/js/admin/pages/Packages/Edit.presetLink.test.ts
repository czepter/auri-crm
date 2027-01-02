// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'

const pageState = vi.hoisted(() => ({
  can: ['manage_settings'] as string[],
}))

vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')
  return {
    Link: { template: '<a :href="href"><slot /></a>', props: ['href'] },
    usePage: () => ({ props: { auth: { can: pageState.can } } }),
    router: { post: vi.fn(), delete: vi.fn() },
    useForm: (initial: Record<string, unknown>) =>
      reactive({
        ...initial,
        errors: {},
        processing: false,
        data: () => initial,
        transform: () => ({ patch: vi.fn() }),
        defaults: vi.fn(),
      }),
  }
})

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/ui/page/FormShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/admin/components/quote/PackageItemsEditor.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/admin/components/quote/ShowcaseImages.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/admin/components/quote/PackagePortalPreview.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/admin/components/quote/PackagePriceSummary.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/ui/preview-overlay', () => ({ PreviewOverlay: { template: '<div><slot /></div>' } }))

import Edit from './Edit.vue'

describe('Packages/Edit.vue gallery preset link role gate (M1)', () => {
  let app: ReturnType<typeof createApp> | undefined

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
  })

  it.each([
    ['admin', ['manage_packages', 'manage_settings'], true],
    ['manager', ['manage_packages'], false],
    ['contributor', [], false],
    ['reader', [], false],
  ])('shows preset link only for roles with manage_settings (%s)', async (_role, can, expectsLink) => {
    pageState.can = can
    const host = document.body.appendChild(document.createElement('div'))
    app = createApp(
      defineComponent({
        render: () =>
          h(Edit as never, {
            package: {
              id: 'pkg-1',
              name: 'Hochzeit',
              description: null,
              isActive: true,
              portalOffered: false,
              portalPriceMode: 'exact',
              portalRequiresDate: true,
              projectTypeKey: null,
              galleryPresetId: 'p-1',
              albumLimit: null,
              showcaseCount: 0,
              items: [],
            },
            projectTypes: [],
            galleryPresets: [{ id: 'p-1', name: 'Hochzeit Klassik' }],
            requests: [],
            catalogItems: [],
            vatRate: 1900,
          } as never),
      }),
    )
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(host)
    await nextTick()

    const link = host.querySelector<HTMLAnchorElement>('a[href="/einstellungen/galerie-vorlagen?vorlage=p-1"]')
    if (expectsLink) {
      expect(link).not.toBeNull()
    } else {
      expect(link).toBeNull()
    }
  })
})
