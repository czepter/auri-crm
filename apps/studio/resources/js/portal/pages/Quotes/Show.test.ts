// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { formatEuros } from '@/lib/money'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', () => ({
  Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
  usePage: () => ({ props: { portalQuoteLegal: {}, portalNav: { messaging: false } } }),
  useForm: (initial: Record<string, unknown>) => ({ ...initial, errors: {}, processing: false, post: vi.fn() }),
}))
vi.mock('@/portal/components/PortalShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/portal/components/PortalHeader.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/portal/components/PortalFooter.vue', () => ({ default: { template: '<div />' } }))

const i18n = () => createI18n({ legacy: false, locale: 'de', messages: { de } })

function quoteProps(overrides: Record<string, unknown> = {}) {
  return {
    contact: { name: 'Anna' },
    showSwitcher: false,
    project: { id: 'p-1', name: 'Hochzeit' },
    canAccept: false,
    quote: {
      id: 'q-1',
      pricingMode: 'classic',
      hourlyRate: null,
      status: 'sent',
      statusLabel: 'Versendet',
      number: 'AN-2026-1',
      validUntil: null,
      total: 150_000,
      discountAmount: 0,
      net: 140_000,
      vatMode: 'standard',
      vatRate: 1900,
      vatNote: null,
      vatAmount: 26_600,
      vatLines: [{ rate: 1900, net: 140_000, vat: 26_600 }],
      figures: { subtotal: 140_000, gross: 166_600, stages: [] },
      items: [
        { id: 'i-1', title: 'Reportage', description: null, isIncluded: false, netTotal: 90_000, selectable: false, selected: false },
        { id: 'i-2', title: 'Album', description: null, isIncluded: false, netTotal: 50_000, selectable: false, selected: false },
      ],
      intro: null,
      outro: null,
      paymentStages: [],
      expired: false,
      acceptedAt: null,
      acceptance: null,
      ...overrides,
    },
  }
}

const render = (overrides: Record<string, unknown> = {}) =>
  renderToString(createSSRApp(Show, quoteProps(overrides)).use(i18n()))

describe('Portal Quotes/Show.vue totals', () => {
  it('shows discounted net and gross even with a stale legacy total', async () => {
    const html = await render()

    expect(html).toContain(formatEuros(90_000))
    expect(html).toContain(formatEuros(50_000))
    expect(html).toContain(formatEuros(140_000))
    expect(html).toContain(formatEuros(26_600))
    expect(html).toContain(formatEuros(166_600))
    expect(html).not.toContain(formatEuros(150_000))
  })

  it('shows subtotal, discount, net, VAT and gross for item + quote discount', async () => {
    const html = await render({
      discountAmount: 7_000,
      net: 133_000,
      vatAmount: 25_270,
      vatLines: [{ rate: 1900, net: 133_000, vat: 25_270 }],
      figures: { subtotal: 140_000, gross: 158_270, stages: [] },
    })

    expect(html).toContain(formatEuros(140_000))
    expect(html).toContain(`−${formatEuros(7_000)}`)
    expect(html).toContain(formatEuros(133_000))
    expect(html).toContain(formatEuros(25_270))
    expect(html).toContain(formatEuros(158_270))
    expect(html).not.toContain(formatEuros(150_000))
  })

  it('shows § 19 total without VAT lines and wraps vatNote without whitespace-nowrap', async () => {
    const html = await render({
      vatMode: 'small_business',
      vatRate: 0,
      vatAmount: 0,
      vatLines: [],
      vatNote: 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
      figures: { subtotal: 140_000, gross: 140_000, stages: [] },
    })

    expect(html).toContain(formatEuros(140_000))
    expect(html).not.toContain(formatEuros(150_000))
    expect(html).not.toContain('USt.')

    const vatRow = html.match(/<tr[^>]*>\s*<td[^>]*colspan="2"[^>]*>Gemäß § 19 UStG[^<]*<\/td>\s*<\/tr>/)
    expect(vatRow).not.toBeNull()
    expect(vatRow![0]).not.toContain('whitespace-nowrap')
    expect(vatRow![0]).toContain('[overflow-wrap:anywhere]')
  })
})
