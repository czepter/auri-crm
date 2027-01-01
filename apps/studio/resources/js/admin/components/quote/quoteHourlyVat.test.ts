import { describe, expect, it } from 'vitest'
import { createSSRApp, h, ref } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import QuotePositionsCard from './QuotePositionsCard.vue'
import { buildPreviewQuote, type QuoteDraft, type VatSettings } from './quotePayload'

// AURIC-409: 6 h zu 200 € zum Satz des Studios (19 %), ein Album zu 500 € mit 7 %.
const STANDARD: VatSettings = { mode: 'standard', rate: 1900, note: null }

function hourlyDraft(): QuoteDraft {
  return {
    pricingMode: 'choice',
    validUntil: '',
    discount: '',
    discountHidden: false,
    intro: '',
    outro: '',
    rows: [{ title: 'Album', description: '', quantity: 1, unitPrice: '500,00', discount: '', vatRate: 700, taxCategory: 'standard', selectable: false, selected: false, outcome: '', hasImage: false }],
    slider: { hourlyRate: '200,00', minHours: 4, maxHours: 10, imagesPerHour: null, hours: 6, stages: [] },
    recipientContact: null,
    recipientStreet: null,
    recipientPostcode: null,
    recipientCity: null,
    timeTitle: null,
    timeDescription: null,
    timeSortOrder: 0,
  }
}

const mixed = [
  { rate: 1900, net: 120_000, vat: 22_800 },
  { rate: 700, net: 50_000, vat: 3_500 },
]

describe('Stundensatz und eigener Satz einer Position', () => {
  it('taxes the hours at the studio rate in the preview', () => {
    const quote = buildPreviewQuote(hourlyDraft(), STANDARD)

    expect(quote.net).toBe(170_000)
    expect(quote.vatLines).toEqual(mixed)
    expect(quote.vatAmount).toBe(26_300)
  })

  it('shows the hours at the studio rate in the editor', async () => {
    const draft = ref(hourlyDraft())
    const app = createSSRApp({
      render: () => h(QuotePositionsCard, { mode: 'choice', quoteId: 'q-1', canManageCatalog: false, packages: [], catalogItems: [], vatSettings: STANDARD, modelValue: draft.value }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const html = (await renderToString(app)).replace(/\s| /g, ' ')

    expect(html).toContain('228,00')
    expect(html).toContain('35,00')
    expect(html).toContain('1.963,00')
    expect(html).not.toContain('119,00')
  })
})
