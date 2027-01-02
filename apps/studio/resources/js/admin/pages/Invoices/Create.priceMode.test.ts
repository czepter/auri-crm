// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Create from './Create.vue'
import meta from './Create.stories'

const sent = vi.hoisted(() => ({ payload: null as Record<string, unknown> | null, errors: {} as Record<string, string> }))

vi.mock('@inertiajs/vue3', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@inertiajs/vue3')>()
  const { reactive } = await import('vue')

  return {
    ...actual,
    usePage: () => ({ props: { auth: { user: { name: 'Team Nordlicht' }, can: [] }, nav: {}, brand: 'Atelier Nordlicht', recent: [], ...meta.parameters.page } }),
    router: { ...actual.router, on: () => () => {} },
    useForm: () => reactive({
      processing: false,
      errors: sent.errors,
      transform: (build: () => Record<string, unknown>) => {
        const send = () => { sent.payload = build() }
        return { post: send, put: send }
      },
    }),
  }
})

const project = (meta.args as { billable: App.Crm.Data.CaseSuggestionData[] }).billable[0]
const line = (id: string, quoteId: string, pricesIncludeVat: boolean) =>
  ({ id, quoteId, title: id, description: null, quantity: 1, unitPrice: 100_000, vatRate: null, taxCategory: 'standard', pricesIncludeVat })
const offer = (id: string) => ({ id, number: id, gross: 100_000, notice: null, gap: null })

const freeRow = { payload: { due_on: '2027-01-15', prices_include_vat: true, items: [{ title: 'frei', description: null, quantity: 1, unit_price: 5_000 }] }, contact: null, id: 'd-1' }

function mount(draft: unknown = null) {
  const app = createApp(Create, {
    ...(meta.args as object),
    draft,
    project,
    studioSettings: { ...(meta.args as { studioSettings: object }).studioSettings, pricesIncludeVat: true },
    quoteLines: { [project.id]: [line('net', 'N', false), line('end', 'E', true)] },
    quoteOffers: { [project.id]: [offer('N'), offer('E')] },
  } as never)
  app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  const root = document.createElement('div')
  document.body.append(root)
  app.mount(root)

  const button = (text: string) => [...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!
  const take = async (id: string) => {
    button(`Angebot ${id}`).click()
    await nextTick()
  }
  const mode = () => {
    sent.payload = null
    button(de.invoicesCreate.saveDraft).click()
    return (sent.payload as Record<string, unknown> | null)?.prices_include_vat
  }

  return { root, take, mode }
}

describe('Preismodus der Rechnung', () => {
  it.each([['N', 'E', false], ['E', 'N', true]])('follows the first quote line on it: %s then %s', async (first, second, included) => {
    const { take, mode } = mount()

    await take(first)
    await take(second)

    expect(mode()).toBe(included)
  })

  it('keeps the unit of a typed price and says so when a line of the other unit joins it', async () => {
    const { root, take, mode } = mount(freeRow)

    await take('N')

    expect(mode()).toBeUndefined()
    expect(root.textContent).toContain(de.invoicesCreate.priceModesMixed)
  })

  it('keeps the unit of a typed price once the quote line is removed', async () => {
    const { root, mode } = mount({ ...freeRow, payload: { ...freeRow.payload, prices_include_vat: false, items: [{ title: 'net', quantity: 1, unit_price: 100_000, quote_item_id: 'net' }, ...freeRow.payload.items] } })
    const click = async (text: string) => {
      ;[...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!.click()
      await nextTick()
    }

    await click('net')
    await click(de.common.remove)

    expect(root.textContent).toContain(de.invoicesCreate.priceModesMixed)
    expect(mode()).toBeUndefined()
  })

  it('returns to the studio once the typed price is cleared', async () => {
    const { root, mode } = mount({ ...freeRow, payload: { ...freeRow.payload, prices_include_vat: false, items: [{ title: 'net', quantity: 1, unit_price: 100_000, quote_item_id: 'net' }, ...freeRow.payload.items] } })
    const click = async (text: string) => {
      ;[...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!.click()
      await nextTick()
    }

    await click('net')
    await click(de.common.remove)

    await click('frei')
    const price = [...root.querySelectorAll('input')].find((input) => input.value.startsWith('50'))!
    price.value = ''
    price.dispatchEvent(new Event('input'))
    await nextTick()

    expect(mode()).toBe(true)
  })

  it.each([[true, true], [false, undefined]])('reads a retyped price in the new unit only after the field was left: %s', async (left, included) => {
    const { root, mode } = mount({ ...freeRow, payload: { ...freeRow.payload, prices_include_vat: false, items: [{ title: 'net', quantity: 1, unit_price: 100_000, quote_item_id: 'net' }, ...freeRow.payload.items] } })
    const click = async (text: string) => {
      ;[...root.querySelectorAll('button')].find((node) => node.textContent?.includes(text))!.click()
      await nextTick()
    }

    await click('net')
    await click(de.common.remove)
    await click('frei')
    const price = [...root.querySelectorAll('input')].find((input) => input.value.startsWith('50'))!
    const type = async (value: string) => {
      price.value = value
      price.dispatchEvent(new Event('input'))
      await nextTick()
    }

    await type('')
    if (left) price.dispatchEvent(new FocusEvent('focusout', { bubbles: true }))
    await nextTick()
    await type('60')

    expect(mode()).toBe(included)
  })

  it('shows why the server refused the price mode', () => {
    sent.errors = { prices_include_vat: 'Netto und Brutto gemischt' }

    expect(mount().root.textContent).toContain('Netto und Brutto gemischt')
    sent.errors = {}
  })
})

describe('Summen der Rechnung', () => {
  it('shows what the invoice calculation answers', async () => {
    const figures = { lines: [45_000], subtotal: 45_000, discountAmount: 0, net: 84_034, vatLines: [{ rate: 1900, net: 84_034, vat: 15_966 }], vatAmount: 15_966, total: 100_000, offset: 55_000, gross: 45_000 }
    const fetched = vi.fn(async (url: string) => new Response(JSON.stringify(url === '/rechnungen/vorschau' ? { figures, vatSettings: { mode: 'standard', rate: 1900, note: null } } : {}), { status: url === '/rechnungen/vorschau' ? 200 : 404 }))
    vi.stubGlobal('fetch', fetched)
    const { root } = mount()

    await vi.waitFor(() => expect(root.textContent).toContain(de.quotes.payable))
    expect(root.textContent!.replaceAll(/\s/g, ' ')).toContain('1.000,00 €')
    vi.unstubAllGlobals()
  })
})
