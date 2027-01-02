import { describe, expect, it } from 'vitest'
import { createSSRApp, h, ref } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import QuotePositionsCard from './QuotePositionsCard.vue'
import type { QuoteDraft, VatSettings } from './quotePayload'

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

describe('Stundensatz und eigener Satz einer Position', () => {
  it('shows the server figures in the editor', async () => {
    const draft = ref(hourlyDraft())
    const figures = {
      lines: [50_000], shown: [50_000], subtotal: 170_000, discountAmount: 0, net: 170_000,
      vatLines: [{ rate: 1900, net: 120_000, vat: 22_800 }, { rate: 700, net: 50_000, vat: 3_500 }],
      vatAmount: 26_300, gross: 196_300, timeAmount: 120_000, hourlyRate: 20_000, stages: [],
      span: { min: 130_000, preselected: 170_000, max: 250_000 }, groups: {},
    }
    const app = createSSRApp({
      render: () => h(QuotePositionsCard, { mode: 'choice', quoteId: 'q-1', canManageCatalog: false, packages: [], catalogItems: [], vatSettings: STANDARD, modelValue: draft.value, initialCalculation: { figures } as never }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const html = (await renderToString(app)).replace(/\s| /g, ' ')

    expect(html).toContain('228,00')
    expect(html).toContain('35,00')
    expect(html).toContain('1.963,00')
    expect(html).not.toContain('119,00')
  })
})
