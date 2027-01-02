// @vitest-environment happy-dom
import { beforeEach, describe, expect, it, vi } from 'vitest'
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

const project = (meta.args as { billable: App.Crm.Data.CaseSuggestionData[] }).billable[0]
const lines = [
  { id: null, timeQuoteId: 'q-1', title: 'Begleitung', description: null, quantity: 6, unitPrice: 20_000, vatRate: 1900, taxCategory: 'standard', discountType: null, discountValue: null },
  { id: 'qi-1', timeQuoteId: null, title: 'Album', description: null, quantity: 1, unitPrice: 50_000, vatRate: 700, taxCategory: 'reduced', discountType: null, discountValue: null },
]
const items = [
  { title: 'Begleitung', quantity: 6, unit_price: 20_000, tax_category: 'standard', time_quote_id: 'q-1' },
  { title: 'Album', quantity: 1, unit_price: 50_000, tax_category: 'reduced', quote_item_id: 'qi-1' },
]

function mount(props: Record<string, unknown>) {
  const app = createApp(Create, { ...(meta.args as object), project, quoteLines: { [project.id]: lines }, ...props } as never)
  app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  const root = document.createElement('div')
  document.body.append(root)
  app.mount(root)

  return root
}

const click = (root: HTMLElement, text: string) => [...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!.click()
const draftWith = (rows: typeof items) => ({ draft: { id: 'dr-1', contact: null, payload: { items: rows } } })
const sentTimeIds = () => (sent.payload!.items as Record<string, unknown>[]).map((item) => item.time_quote_id)

// AURIC-409: der Zeitpreis in der Rechnungsmaske.
describe('Zeitzeile aus dem Angebot', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
    sent.payload = null
  })

  it('keeps the link of a saved draft', () => {
    const root = mount(draftWith([items[0]]))
    click(root, de.invoicesCreate.saveDraft)

    expect(sentTimeIds()).toEqual(['q-1'])
  })

  it('sends the link of a taken line', async () => {
    const root = mount({})
    click(root, 'Positionen aus dem Angebot')
    await nextTick()
    click(root, de.invoicesCreate.saveDraft)

    expect(sentTimeIds()).toEqual(['q-1', undefined])
  })

  it.each([
    ['all lines as taken', items, true],
    ['a changed quantity', [{ ...items[0], quantity: 5 }, items[1]], false],
    ['a missing line', [items[0]], false],
  ])('names both totals only for %s', (_, rows, shown) => {
    const root = mount({ quoteGap: { [project.id]: { quote: 181_900, invoice: 196_300 } }, ...draftWith(rows) })

    expect(root.textContent?.includes('Das Angebot nennt')).toBe(shown)
  })
})
