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

// AURIC-409: die Maske übernimmt den Rabatt einer Angebotszeile.
describe('Positionen aus dem Angebot', () => {
  it('keeps the discount of each quote line', async () => {
    const project = (meta.args as { billable: App.Crm.Data.CaseSuggestionData[] }).billable[0]
    const lines = [
      { id: 'qi-1', title: 'Reportage', description: null, quantity: 1, unitPrice: 100_000, vatRate: null, discountType: 'percentage', discountValue: 1000 },
      { id: 'qi-2', title: 'Album', description: null, quantity: 1, unitPrice: 50_000, vatRate: null, discountType: 'amount', discountValue: 5_000 },
    ]
    const app = createApp(Create, { ...(meta.args as object), project, quoteLines: { [project.id]: lines } } as never)
    app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.createElement('div')
    document.body.append(root)
    app.mount(root)

    const button = (text: string) => [...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!
    button('Positionen aus dem Angebot').click()
    await nextTick()
    button(de.invoicesCreate.saveDraft).click()

    const items = (sent.payload!.items as Record<string, unknown>[]).filter((item) => item.quote_item_id)

    expect(items.map((item) => [item.quote_item_id, item.discount_type, item.discount_value])).toEqual([
      ['qi-1', 'percentage', 1000],
      ['qi-2', 'amount', 5_000],
    ])
  })
})

// AURIC-444: eine Rate ohne klares Angebot.
describe('Unklare Rate', () => {
  it.each([true, false])('warns once it is on the invoice: %s', async (unclear) => {
    const project = (meta.args as { billable: App.Crm.Data.CaseSuggestionData[] }).billable[0]
    const rates = { [project.id]: [{ id: 'ra-9', label: 'Restzahlung', amount: 29_500, dueOn: '2026-11-22', unclear }] }
    const app = createApp(Create, { ...(meta.args as object), project, rates } as never)
    app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.createElement('div')
    document.body.append(root)
    app.mount(root)

    expect(root.textContent).not.toContain(de.payments.issueUnclearQuote)

    ;[...root.querySelectorAll('button')].find((node) => node.textContent?.includes('Restzahlung'))!.click()
    await nextTick()

    expect(root.textContent!.includes(de.payments.issueUnclearQuote)).toBe(unclear)
  })
})
