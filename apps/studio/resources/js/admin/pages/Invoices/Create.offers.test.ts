// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Create from './Create.vue'
import meta from './Create.stories'

const sent = vi.hoisted(() => ({ payload: null as Record<string, unknown> | null }))

vi.mock('@inertiajs/vue3', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@inertiajs/vue3')>()
  const { reactive } = await import('vue')

  return {
    ...actual,
    usePage: () => ({ props: { auth: { user: { name: 'Team Nordlicht' }, can: [] }, nav: {}, brand: 'Atelier Nordlicht', recent: [], ...meta.parameters.page } }),
    router: { ...actual.router, on: () => () => {} },
    useForm: () => {
      const form = reactive({
        processing: false,
        errors: {},
        transform: (build: () => Record<string, unknown>) => {
          const send = () => { sent.payload = build() }
          return { post: send, put: send }
        },
      })
      return form
    },
  }
})

const line = (id: string, quoteId: string, title: string) => ({ id, quoteId, title, description: null, quantity: 1, unitPrice: 50_000, vatRate: 700, discountType: null, discountValue: null })
const offer = (id: string, number: string, gross: number, extra = {}) => ({ id, number, gross, notice: null, gap: null, ...extra })

// AURIC-444: je angenommenem Angebot ein Knopf.
describe('Positionen aus mehreren Angeboten', () => {
  it('takes the lines of the chosen quote only, with its own hints', async () => {
    const project = (meta.args as { billable: App.Crm.Data.CaseSuggestionData[] }).billable[0]
    const app = createApp(Create, {
      ...(meta.args as object),
      project,
      quoteLines: { [project.id]: [line('qi-1', 'q-1', 'Reportage'), line('qi-2', 'q-2', 'Album')] },
      quoteOffers: { [project.id]: [offer('q-1', 'AN-1', 119_000), offer('q-2', 'AN-2', 53_500, { gap: { quote: 53_500, invoice: 54_000 } })] },
    } as never)
    app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.createElement('div')
    document.body.append(root)
    app.mount(root)

    const button = (text: string) => [...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!

    expect(button('Positionen aus Angebot AN-1 · 1.190,00\u00a0€')).toBeDefined()
    expect(root.textContent).not.toContain('Das Angebot nennt')

    button('Positionen aus Angebot AN-2 · 535,00\u00a0€').click()
    await nextTick()

    expect(root.textContent).toContain('Das Angebot nennt')
    expect(button('Positionen aus Angebot AN-2')).toBeUndefined()
    expect(button('Positionen aus Angebot AN-1')).toBeDefined()

    button(de.invoicesCreate.saveDraft).click()
    const items = (sent.payload!.items as Record<string, unknown>[]).filter((item) => item.quote_item_id)

    expect(items.map((item) => item.quote_item_id)).toEqual(['qi-2'])
  })
})
