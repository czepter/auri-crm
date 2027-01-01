import { describe, expect, it } from 'vitest'
import { quoteImportPayload, type QuoteImportState } from './quoteImport'

const state = (override: Partial<QuoteImportState> = {}): QuoteImportState => ({
  number: 'A-2019-07',
  caseId: 'case-1',
  sentOn: '2019-06-21',
  validUntil: '',
  status: 'accepted',
  acceptedOn: '2019-06-28',
  mode: 'total',
  gross: '1190,00',
  rate: 1900,
  vat: '190,00',
  vatEdited: false,
  items: [],
  discount: { type: null, value: null },
  total: '',
  ...override,
})

describe('quoteImportPayload', () => {
  it('sends the gross and the rate, with the project and the outcome', () => {
    expect(quoteImportPayload(state())).toEqual({
      number: 'A-2019-07',
      total: 119_000,
      vat_rate: 1900,
      case_id: 'case-1',
      sent_on: '2019-06-21',
      valid_until: null,
      status: 'accepted',
      accepted_on: '2019-06-28',
    })
  })

  it('sends one tax line for a VAT amount that was edited', () => {
    expect(quoteImportPayload(state({ vat: '190,01', vatEdited: true })).tax_lines).toEqual([{ rate: 1900, net: 99_999, vat: 19_001 }])
  })

  it('sends the items and the total on the paper in items mode', () => {
    const items = [{ title: 'Hochzeit', description: null, quantity: 1, unit_price: 100_000, discount_type: null, discount_value: null, vat_rate: 1900 }]

    expect(quoteImportPayload(state({ mode: 'items', items, total: '1190,00' }))).toMatchObject({ total: 119_000, items })
  })

  it('drops the acceptance date unless the quote was accepted', () => {
    expect(quoteImportPayload(state({ status: 'sent' })).accepted_on).toBeNull()
  })

  it('keeps a valid-until day', () => {
    expect(quoteImportPayload(state({ validUntil: '2019-07-21' })).valid_until).toBe('2019-07-21')
  })
})
