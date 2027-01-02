import { describe, expect, it } from 'vitest'
import { buildQuotePayload, rowsFromInvoiceItems, type QuoteDraft, type VatSettings } from './quotePayload'

const STANDARD: VatSettings = { mode: 'standard', rate: 1900, note: null }
// effectiveVatRate() always zeroes the rate under small_business (see
// StudioSettings::current()) — ReadQuoteWorkspace never sends a nonzero one here.
const SMALL_BUSINESS: VatSettings = { mode: 'small_business', rate: 0, note: 'Kleinunternehmer nach § 19 UStG' }

function baseDraft(pricingMode: QuoteDraft['pricingMode']): QuoteDraft {
  return {
    pricingMode,
    validUntil: '2026-10-01',
    discount: '',
    discountHidden: false,
    intro: '',
    outro: '',
    rows: [],
    slider: {
      hourlyRate: '',
      minHours: null,
      maxHours: null,
      imagesPerHour: null,
      hours: null,
      stages: [
        { percent: 30, label: 'Bei der Zusage', minimum: '500', note: 'wird mit Schlussrechnung verrechnet', dueOn: '2026-11-27', fixed: false },
        { percent: 70, label: 'Am Termin', minimum: '', note: '', dueOn: '', fixed: false },
      ],
    },
    recipientContact: 'contact-1',
    recipientStreet: 'Musterstraße 1',
    recipientPostcode: '10115',
    recipientCity: 'Berlin',
    timeTitle: 'Hochzeit',
    timeDescription: 'Trauung und Feier',
    timeSortOrder: 0,
  }
}

function classicDraft(): QuoteDraft {
  const draft = baseDraft('classic')

  draft.rows = [
    {
      id: 'item-1',
      title: 'Fine-Art-Album',
      description: 'Handgebunden',
      quantity: 2,
      unitPrice: '690,00',
      discount: '10%',
      vatRate: null,
      taxCategory: 'standard',
      selectable: false,
      selected: false,
      outcome: '',
      hasImage: false,
    },
  ]

  return draft
}

function choiceDraft(): QuoteDraft {
  const draft = baseDraft('choice')

  draft.slider.hourlyRate = '250,00'
  draft.slider.minHours = 3
  draft.slider.maxHours = 12
  draft.slider.hours = 5
  draft.rows = [
    {
      id: 'item-2',
      title: 'Reportage',
      description: '',
      quantity: 2,
      unitPrice: '690,00',
      discount: '10%',
      vatRate: null,
      taxCategory: 'standard',
      selectable: true,
      selected: false,
      outcome: 'Digitale Bilder',
      hasImage: false,
    },
  ]

  return draft
}

describe('buildQuotePayload', () => {
  it('markiert den klassischen Entwurf als classic', () => {
    const payload = buildQuotePayload(classicDraft(), { canManageCatalog: false })

    expect(payload.pricing_mode).toBe('classic')
  })

  it('markiert den Auswahl-Entwurf als choice', () => {
    const payload = buildQuotePayload(choiceDraft(), { canManageCatalog: false })

    expect(payload.pricing_mode).toBe('choice')
  })

  it('liest den Modus aus dem Feld, nicht aus dem Stundensatz', () => {
    const draft = choiceDraft()
    draft.slider.hourlyRate = ''

    const payload = buildQuotePayload(draft, { canManageCatalog: false })

    expect(payload.pricing_mode).toBe('choice')
    expect(payload.items).toHaveLength(1)
  })

  it.each([
    ['classic', classicDraft()],
    ['choice', choiceDraft()],
  ])('trägt Menge, Preis, Rabatt, Auswahl und id auf jeder Zeile im %s-Modus', (_mode, draft) => {
    const payload = buildQuotePayload(draft, { canManageCatalog: false })

    expect(payload.items).toHaveLength(1)

    const item = payload.items[0] as Record<string, unknown>

    for (const key of [
      'id',
      'quantity',
      'unit_price',
      'discount_type',
      'discount_value',
      'selectable',
      'selected',
      'outcome',
    ]) {
      expect(item).toHaveProperty(key)
    }

    expect(item.quantity).toBe(2)
    expect(item.discount_type).toBe('percentage')
  })

  it.each([
    ['classic', classicDraft()],
    ['choice', choiceDraft()],
  ])('schickt beide Zahlungsstufen im %s-Modus mit', (_mode, draft) => {
    const payload = buildQuotePayload(draft, { canManageCatalog: false })

    expect(payload.stages).toHaveLength(2)
    expect(payload.stages[0]).toMatchObject({ percent: 30, label: 'Bei der Zusage', note: 'wird mit Schlussrechnung verrechnet', due_on: '2026-11-27' })
    expect(payload.stages[1]).toMatchObject({ percent: 70, label: 'Am Termin', note: null, due_on: null })
  })

  it.each([
    ['classic', classicDraft()],
    ['choice', choiceDraft()],
  ])('reicht Empfänger und Zeitzeile unverändert durch im %s-Modus', (_mode, draft) => {
    const payload = buildQuotePayload(draft, { canManageCatalog: false })

    expect(payload.recipient_contact).toBe('contact-1')
    expect(payload.recipient_street).toBe('Musterstraße 1')
    expect(payload.recipient_postcode).toBe('10115')
    expect(payload.recipient_city).toBe('Berlin')
    expect(payload.time_title).toBe('Hochzeit')
    expect(payload.time_description).toBe('Trauung und Feier')
  })

  it('schickt den Zeilenrabatt in Basispunkten', () => {
    expect(buildQuotePayload(classicDraft(), { canManageCatalog: false }).items[0].discount_value).toBe(1000)
  })
})

describe('rowsFromInvoiceItems', () => {
  it('restores the rows buildQuotePayload wrote', () => {
    const draft = classicDraft()
    draft.rows = [
      { ...draft.rows[0], title: 'Abzüge', description: 'Format A4', quantity: 2, unitPrice: '20.00', discount: '10%', vatRate: 1900, installmentId: 'ra-1', quoteItemId: 'qi-1' },
    ]

    const { items } = buildQuotePayload(draft, { canManageCatalog: false })
    const restored = rowsFromInvoiceItems(items.map((item) => ({ ...item, installment_id: 'ra-1', quote_item_id: 'qi-1' })))

    expect(restored).toEqual([expect.objectContaining({
      title: 'Abzüge', description: 'Format A4', quantity: 2, unitPrice: '20.00', discount: '10,00 %', taxCategory: 'standard', installmentId: 'ra-1', quoteItemId: 'qi-1',
    })])
  })
})

describe('package image reference', () => {
  it('travels only until the row has an id', () => {
    const draft = classicDraft()
    draft.rows = [
      { ...draft.rows[0], id: undefined, packageItemId: 'pi-1' },
      { ...draft.rows[0], id: 'q-1', packageItemId: 'pi-2' },
    ]

    const items = buildQuotePayload(draft, { canManageCatalog: false }).items

    expect(items.map((item) => item.package_item_id)).toEqual(['pi-1', undefined])
  })
})
