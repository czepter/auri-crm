// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { formatEuros, formatEurosRounded } from '@/lib/money'
import { summaryRows } from '@/admin/lib/quoteSummary'
import LineItems from './LineItems.vue'
import QuotePortalPreview from './QuotePortalPreview.vue'
import type { QuoteDraft, VatSettings } from './quotePayload'

const i18n = () => createI18n({ legacy: false, locale: 'de', messages: { de } })

function baseDraft(overrides: Partial<QuoteDraft> = {}): QuoteDraft {
  return {
    pricingMode: 'classic',
    validUntil: '',
    discount: '',
    discountHidden: false,
    intro: '',
    outro: '',
    rows: [
      {
        id: '1',
        title: 'Reportage',
        description: '',
        quantity: 1,
        unitPrice: '1000',
        discount: '10%',
        vatRate: null,
        taxCategory: 'standard',
        selectable: false,
        selected: false,
        outcome: '',
        hasImage: false,
      },
      {
        id: '2',
        title: 'Album',
        description: '',
        quantity: 1,
        unitPrice: '500',
        discount: '',
        vatRate: null,
        taxCategory: 'standard',
        selectable: false,
        selected: false,
        outcome: '',
        hasImage: false,
      },
    ],
    slider: { hourlyRate: '', minHours: null, maxHours: null, imagesPerHour: null, hours: null, stages: [] },
    recipientContact: null,
    recipientStreet: null,
    recipientPostcode: null,
    recipientCity: null,
    timeTitle: null,
    timeDescription: null,
    timeSortOrder: 0,
    ...overrides,
  }
}

const standardVat: VatSettings = { mode: 'standard', rate: 1900, note: null }
const smallBusinessVat: VatSettings = {
  mode: 'small_business',
  rate: 0,
  note: 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
}

const renderPreview = (draft: QuoteDraft, vatSettings: VatSettings = standardVat) =>
  renderToString(
    createSSRApp(QuotePortalPreview, {
      quoteId: 'q-1',
      draft,
      projectName: 'Hochzeit',
      vatSettings,
    }).use(i18n()),
  )

describe('quote item discount totals', () => {
  it('uses netTotal in LineItems when provided and falls back to unitPrice * quantity', async () => {
    const html = await renderToString(
      createSSRApp(LineItems, {
        items: [
          { id: '1', title: 'Reportage', quantity: 1, unitPrice: 100_000, netTotal: 90_000 },
          { id: '2', title: 'Album', quantity: 2, unitPrice: 25_000 },
        ],
      }).use(i18n()),
    )

    expect(html).toContain(formatEurosRounded(90_000))
    expect(html).not.toContain(formatEurosRounded(100_000))
    expect(html).toContain(formatEurosRounded(50_000))
  })

  it('computes consistent studio card summaryRows even with a stale legacy pre-item-discount total', () => {
    const makeQuote = (overrides: Partial<App.Quotes.Data.QuoteData>) =>
      ({
        hourlyRate: null,
        status: 'sent',
        vatMode: 'standard',
        total: 150_000,
        discountAmount: 0,
        net: 140_000,
        vatAmount: 26_600,
        vatLines: [{ rate: 1900, net: 140_000, vat: 26_600 }],
        ...overrides,
      }) as App.Quotes.Data.QuoteData

    expect(summaryRows(makeQuote({})).map((r) => [r.label, r.value])).toEqual([
      ['quotes.net', formatEuros(140_000)],
      ['quotes.vat', formatEuros(26_600)],
      ['quotes.total', formatEuros(166_600)],
    ])

    expect(
      summaryRows(
        makeQuote({
          discountAmount: 7_000,
          net: 133_000,
          vatAmount: 25_270,
          vatLines: [{ rate: 1900, net: 133_000, vat: 25_270 }],
        }),
      ).map((r) => [r.label, r.value]),
    ).toEqual([
      ['quotes.subtotal', formatEuros(140_000)],
      ['quotes.discount', `−${formatEuros(7_000)}`],
      ['quotes.net', formatEuros(133_000)],
      ['quotes.vat', formatEuros(25_270)],
      ['quotes.total', formatEuros(158_270)],
    ])

    expect(
      summaryRows(
        makeQuote({
          vatMode: 'small_business',
          vatAmount: 0,
          vatLines: [],
        }),
      ).map((r) => [r.label, r.value]),
    ).toEqual([['quotes.total', formatEuros(140_000)]])

    expect(
      summaryRows(
        makeQuote({
          vatMode: 'small_business',
          discountAmount: 7_000,
          net: 133_000,
          vatAmount: 0,
          vatLines: [],
        }),
      ).map((r) => [r.label, r.value]),
    ).toEqual([
      ['quotes.subtotal', formatEuros(140_000)],
      ['quotes.discount', `−${formatEuros(7_000)}`],
      ['quotes.total', formatEuros(133_000)],
    ])
  })

  it('renders identical totals in QuotePortalPreview across item discount, quote discount, hidden discount, mixed VAT and § 19', async () => {
    const itemOnly = await renderPreview(baseDraft())
    expect(itemOnly).toContain(formatEuros(90_000))
    expect(itemOnly).toContain(formatEuros(50_000))
    expect(itemOnly).toContain(formatEuros(140_000))
    expect(itemOnly).toContain(formatEuros(26_600))
    expect(itemOnly).toContain(formatEuros(166_600))
    expect(itemOnly).not.toContain(formatEuros(150_000))

    const combined = await renderPreview(baseDraft({ discount: '5%' }))
    expect(combined).toContain(formatEuros(140_000))
    expect(combined).toContain(`−${formatEuros(7_000)}`)
    expect(combined).toContain(formatEuros(133_000))
    expect(combined).toContain(formatEuros(25_270))
    expect(combined).toContain(formatEuros(158_270))

    const hidden = await renderPreview(baseDraft({ discount: '5%', discountHidden: true }))
    expect(hidden).not.toContain('Rabatt')
    expect(hidden).toContain(formatEuros(133_000))
    expect(hidden).toContain(formatEuros(25_270))
    expect(hidden).toContain(formatEuros(158_270))

    const mixedRows = baseDraft().rows.map((row, idx) => ({ ...row, vatRate: idx === 0 ? 1900 : 700 }))
    const mixed = await renderPreview(baseDraft({ rows: mixedRows }))
    expect(mixed).toContain(formatEuros(140_000))
    expect(mixed).toContain(formatEuros(17_100))
    expect(mixed).toContain(formatEuros(3_500))
    expect(mixed).toContain(formatEuros(160_600))

    const smallBusiness = await renderPreview(baseDraft(), smallBusinessVat)
    expect(smallBusiness).toContain(formatEuros(140_000))
    expect(smallBusiness).not.toContain('USt.')
    const vatRow = smallBusiness.match(/<tr[^>]*>\s*<td[^>]*colspan="2"[^>]*>Gemäß § 19 UStG[^<]*<\/td>\s*<\/tr>/)
    expect(vatRow).not.toBeNull()
    expect(vatRow![0]).not.toContain('whitespace-nowrap')
    expect(vatRow![0]).toContain('[overflow-wrap:anywhere]')
  })
})
