// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import type { PackageItemRow } from '@/admin/lib/packageItem'
import de from '@/locales/de.json'
import Create from './Create.vue'

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/ui/page/FormShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/admin/components/quote/PackagePriceSummary.vue', () => ({ default: { template: '<div />' } }))

vi.mock('@/admin/components/quote/PackageItemsEditor.vue', () => ({
  default: defineComponent({
    props: { modelValue: { type: Array, required: true } },
    emits: ['update:modelValue'],
    setup(_props, { emit }) {
      const seed = () =>
        emit('update:modelValue', [
          { title: 'Album', description: '', quantity: 1, unitPrice: '400,00', taxCategory: 'reduced', selectable: false, selected: false, hasImage: false },
          { title: 'Reportage', description: '', quantity: 1, unitPrice: '1000,00', taxCategory: 'standard', selectable: false, selected: false, hasImage: false },
          { title: 'Standard', description: '', quantity: 1, unitPrice: '200,00', taxCategory: 'standard', selectable: false, selected: false, hasImage: false },
        ] satisfies PackageItemRow[])

      return () => h('button', { type: 'button', 'data-seed': '', onClick: seed }, 'seed')
    },
  }),
}))

const flush = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('Packages/Create.vue', () => {
  it('sends item tax categories when creating a package', async () => {
    const sent: Record<string, unknown>[] = []

    vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
      sent.push(JSON.parse(JSON.stringify(options.data)))
      options.onFinish?.({})
    }) as never)

    const host = document.body.appendChild(document.createElement('div'))
    const app = createApp(defineComponent({ render: () => h(Create as never, { catalogItems: [] } as never) }))
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.config.globalProperties.$page = { props: {} } as never
    app.mount(host)

    const name = host.querySelector<HTMLInputElement>('#name')!
    name.value = 'Hochzeitspaket'
    name.dispatchEvent(new Event('input'))
    host.querySelector<HTMLButtonElement>('[data-seed]')!.click()
    await flush()

    host.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()

    expect(sent).toHaveLength(1)
    expect((sent[0].items as Array<{ tax_category?: string }>).map((item) => item.tax_category)).toEqual(['reduced', 'standard', 'standard'])
  })
})
