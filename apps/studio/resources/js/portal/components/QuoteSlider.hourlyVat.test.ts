// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '../../locales/de.json'
import QuoteSlider from './QuoteSlider.vue'

vi.mock('@inertiajs/vue3', async () => import('../../../../.storybook/inertia'))

// AURIC-409: 6 h zu 200 € zum Satz des Studios (19 %), ein Album zu 500 € mit 7 %.
describe('QuoteSlider mit Stundensatz und eigenem Satz einer Position', () => {
  it('shows the total the server computed', () => {
    setPage({})
    const quote = {
      status: 'sent',
      pricingMode: 'choice',
      hourlyRate: 20_000,
      minHours: 4,
      maxHours: 10,
      hours: 6,
      imagesPerHour: null,
      validUntil: null,
      discountType: null,
      discountValue: null,
      discountHidden: false,
      showcaseCount: 0,
      paymentStages: [],
      vatMode: 'standard',
      vatRate: 1900,
      net: 170_000,
      timeAmount: null,
      figures: { lines: [50_000], shown: [50_000], subtotal: 170_000, discountAmount: 0, net: 170_000, vatLines: [], vatAmount: 0, gross: 196_300, timeAmount: 120_000, hourlyRate: 20_000, stages: [] },
      items: [{ id: 'album', title: 'Album', netTotal: 50_000, vatRate: 700, selectable: false, selected: false, isIncluded: false, hasImage: false }],
    } as unknown as App.Quotes.Data.QuoteData
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({ render: () => h(QuoteSlider, { project: { id: 'p1', name: 'P' }, quote, canAccept: false, expired: false, acceptedAt: null }) })
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    expect(root.querySelector('aside')!.textContent).toContain('1.963,00')
  })
})
