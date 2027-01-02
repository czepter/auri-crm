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

const renderPreview = (draft: QuoteDraft, quote: Record<string, unknown>, vatSettings: VatSettings = standardVat) =>
  renderToString(
    createSSRApp(QuotePortalPreview, {
      quoteId: 'q-1',
      draft,
      projectName: 'Hochzeit',
      vatSettings,
      initialCalculation: { quote } as never,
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
        figures: { subtotal: 140_000, gross: 166_600 },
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
          figures: { subtotal: 140_000, gross: 158_270 } as App.Quotes.Data.QuoteFiguresData,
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

  // The amounts are the server's: tests/Feature/Tax/QuoteFiguresTest.php computes the same numbers.
  it('renders the server totals in QuotePortalPreview', async () => {
    const quote = (overrides: Partial<App.Quotes.Data.QuoteData>, gross: number) => ({
      pricingMode: 'classic',
      hourlyRate: null,
      intro: null,
      outro: null,
      validUntil: null,
      vatMode: 'standard',
      vatNote: null,
      net: 140_000,
      discountAmount: 0,
      vatLines: [{ rate: 1900, net: 140_000, vat: 26_600 }],
      items: [
        { id: '1', title: 'Reportage', netTotal: 90_000, selectable: false, selected: false, isIncluded: false },
        { id: '2', title: 'Album', netTotal: 50_000, selectable: false, selected: false, isIncluded: false },
      ],
      figures: { subtotal: 140_000, gross, stages: [] },
      ...overrides,
    })

    const itemOnly = await renderPreview(baseDraft(), quote({}, 166_600))
    for (const amount of [90_000, 50_000, 140_000, 26_600, 166_600]) expect(itemOnly).toContain(formatEuros(amount))
    expect(itemOnly).not.toContain(formatEuros(150_000))

    const combined = await renderPreview(baseDraft({ discount: '5%' }), quote({ discountAmount: 7_000, net: 133_000, vatLines: [{ rate: 1900, net: 133_000, vat: 25_270 }] }, 158_270))
    for (const amount of [140_000, 133_000, 25_270, 158_270]) expect(combined).toContain(formatEuros(amount))
    expect(combined).toContain(`−${formatEuros(7_000)}`)

    const smallBusiness = await renderPreview(baseDraft(), quote({ vatMode: 'small_business', vatNote: smallBusinessVat.note, vatLines: [] }, 140_000), smallBusinessVat)
    expect(smallBusiness).toContain(formatEuros(140_000))
    expect(smallBusiness).not.toContain('USt.')
    const vatRow = smallBusiness.match(/<tr[^>]*>\s*<td[^>]*colspan="2"[^>]*>Gemäß § 19 UStG[^<]*<\/td>\s*<\/tr>/)
    expect(vatRow).not.toBeNull()
    expect(vatRow![0]).not.toContain('whitespace-nowrap')
    expect(vatRow![0]).toContain('[overflow-wrap:anywhere]')
  })
})
