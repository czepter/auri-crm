import { describe, expect, it } from 'vitest'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import {
  canExtendValidity,
  extendValidityMinDate,
  extendValidityPreset,
  orderQuoteTimeline,
  quoteBanner,
  quoteHeadline,
} from './quoteView'

const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
const t = i18n.global.t

const TODAY = '2026-12-28'

const baseQuote = (over: Partial<App.Quotes.Data.QuoteData> = {}): App.Quotes.Data.QuoteData => ({
  id: 'q-1',
  number: 'AN-2026-4',
  status: 'sent',
  statusLabel: 'Gesendet',
  pricingMode: 'classic',
  isAddendum: false,
  predecessorNumber: null,
  validUntil: '2027-01-01',
  sentAt: '2026-12-21T10:00:00+01:00',
  sentChannel: 'mail',
  acceptedAt: null,
  acceptedVia: null,
  net: 64000,
  figures: { gross: 64000 } as App.Quotes.Data.QuoteFiguresData,
  total: 64000,
  discountType: null,
  discountValue: null,
  discountAmount: 0,
  discountHidden: false,
  vatMode: 'exempt',
  vatRate: 0,
  vatAmount: 0,
  vatNote: null,
  vatLines: [],
  vatCoversTime: false,
  intro: null,
  outro: null,
  hourlyRate: null,
  minHours: null,
  maxHours: null,
  imagesPerHour: null,
  hours: null,
  timeTitle: null,
  timeDescription: null,
  timeSortOrder: null,
  recipientContact: null,
  recipientStreet: null,
  recipientPostcode: null,
  recipientCity: null,
  portalUrl: 'https://portal.example.test/a/tok',
  imported: false,
  items: [],
  paymentStages: [],
  showcasePaths: [],
  ...over,
} as App.Quotes.Data.QuoteData)

const view = (over: Partial<App.Documents.Data.DocumentViewData> = {}): App.Documents.Data.DocumentViewData => ({
  id: 'v-1',
  viewedAt: '2026-12-22T14:30:00+01:00',
  via: 'link',
  device: 'iPhone',
  network: null,
  counts: true,
  ...over,
})

describe('quoteView (AURIC-817 Fallmatrix)', () => {
  it('QV-1: allows extending a sent quote with future validUntil and computes min/preset dates', () => {
    const q = baseQuote({ status: 'sent', validUntil: '2027-01-01' })

    expect(canExtendValidity(q, true, TODAY)).toBe(true)
    expect(extendValidityMinDate(q, TODAY)).toBe('2027-01-02')
    expect(extendValidityPreset(q, 7, TODAY)).toBe('2027-01-08')
    expect(extendValidityPreset(q, 14, TODAY)).toBe('2027-01-15')
  })

  it('QV-2: allows extending a sent quote without existing validUntil starting from today', () => {
    const q = baseQuote({ status: 'sent', validUntil: null })

    expect(canExtendValidity(q, true, TODAY)).toBe(true)
    expect(extendValidityMinDate(q, TODAY)).toBe('2026-12-28')
    expect(extendValidityPreset(q, 7, TODAY)).toBe('2027-01-04')
  })

  it('QV-3: forbids extending expired quotes or sent quotes already past validUntil', () => {
    expect(canExtendValidity(baseQuote({ status: 'expired', validUntil: '2026-12-20' }), true, TODAY)).toBe(false)
    expect(canExtendValidity(baseQuote({ status: 'sent', validUntil: '2026-12-27' }), true, TODAY)).toBe(false)
  })

  it('QV-4: forbids extending without permission, or on accepted, draft, superseded, or imported quotes', () => {
    expect(canExtendValidity(baseQuote(), false, TODAY)).toBe(false)
    expect(canExtendValidity(baseQuote({ status: 'accepted' }), true, TODAY)).toBe(false)
    expect(canExtendValidity(baseQuote({ status: 'draft' }), true, TODAY)).toBe(false)
    expect(canExtendValidity(baseQuote({ status: 'superseded' }), true, TODAY)).toBe(false)
    expect(canExtendValidity(baseQuote({ imported: true }), true, TODAY)).toBe(false)
  })

  it('QV-5: builds status-aware headlines matching Board 08 without middle dots', () => {
    expect(quoteHeadline(baseQuote({ validUntil: '2027-01-01' }), t, TODAY)).toBe('640\u00a0€ warten auf Zusage, noch 4 Tage')
    expect(quoteHeadline(baseQuote({ validUntil: '2026-12-29' }), t, TODAY)).toBe('640\u00a0€ warten auf Zusage, noch 1 Tag')
    expect(quoteHeadline(baseQuote({ validUntil: '2026-12-28' }), t, TODAY)).toBe('640\u00a0€ warten auf Zusage, heute')
    expect(quoteHeadline(baseQuote({ validUntil: '2026-12-26' }), t, TODAY)).toBe('640\u00a0€, abgelaufen seit 26.12.2026')
    expect(quoteHeadline(baseQuote({ validUntil: null }), t, TODAY)).toBe('640\u00a0€ warten auf Zusage')
    expect(quoteHeadline(baseQuote({ status: 'accepted' }), t, TODAY)).toBe('640\u00a0€ angenommen')
    expect(quoteHeadline(baseQuote({ status: 'expired' }), t, TODAY)).toBe('640\u00a0€, abgelaufen')
    expect(quoteHeadline(baseQuote({ status: 'superseded' }), t, TODAY)).toBe('Angebot AN-2026-4, ersetzt')
  })

  it('QV-6: ignores non-counting preview views and formats reminder modes cleanly', () => {
    const q = baseQuote({ validUntil: '2027-01-01' })

    const previewOnly = quoteBanner(q, [view({ counts: false })], null, t, TODAY)
    expect(previewOnly?.title).toBe('Noch nicht geöffnet')
    expect(previewOnly?.detail).toBe('Gültig bis 01.01.2027.')

    const openedAuto = quoteBanner(
      q,
      [view({ counts: true, viewedAt: '2026-12-22T14:30:00+01:00' })],
      { at: '2026-12-30T09:00:00+01:00', mode: 'auto' },
      t,
      TODAY,
    )
    expect(openedAuto?.title).toBe('Geöffnet am 22.12., noch keine Antwort')
    expect(openedAuto?.detail).toBe('Erinnerung geht am 30.12. automatisch raus. Gültig bis 01.01.2027.')
    expect(openedAuto?.tone).toBe('accent')

    const openedDraft = quoteBanner(
      q,
      [view({ counts: true, viewedAt: '2026-12-22T14:30:00+01:00' })],
      { at: '2026-12-30T09:00:00+01:00', mode: 'draft' },
      t,
      TODAY,
    )
    expect(openedDraft?.detail).toBe('Erinnerung am 30.12. als Entwurf geplant. Gültig bis 01.01.2027.')
  })

  it('QV-7: orders quote timeline chronologically and optionally removes duplicate followUp row', () => {
    const entries: App.Documents.Data.TimelineEntryData[] = [
      { kind: 'followUp', on: null, detail: null, amount: null, count: null, href: '/angebote/q-1/nachfassen', next: true, id: null },
      { kind: 'reminderPlanned', on: '2026-12-30T09:00:00+01:00', detail: null, amount: null, count: null, href: null, next: true, id: null },
      { kind: 'expires', on: '2027-01-01', detail: null, amount: null, count: null, href: null, next: true, id: null },
      { kind: 'viewed', on: '2026-12-22T14:30:00+01:00', detail: null, amount: null, count: 1, href: null, next: false, id: 'views' },
      { kind: 'sent', on: '2026-12-21T10:05:00+01:00', detail: 'per E-Mail', amount: null, count: null, href: null, next: false, id: null },
      { kind: 'created', on: '2026-12-21T10:00:00+01:00', detail: null, amount: null, count: null, href: null, next: false, id: null },
    ]

    expect(orderQuoteTimeline(entries, true).map((e) => e.kind)).toEqual([
      'created',
      'sent',
      'viewed',
      'reminderPlanned',
      'expires',
    ])

    expect(orderQuoteTimeline(entries, false).map((e) => e.kind)).toEqual([
      'created',
      'sent',
      'viewed',
      'followUp',
      'reminderPlanned',
      'expires',
    ])
  })
})
