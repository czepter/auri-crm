import { describe, expect, it } from 'vitest'
import { importPayload, vatOf, type ImportState } from './invoiceImport'

const state = (override: Partial<ImportState> = {}): ImportState => ({
  number: '2019-0114',
  issuedOn: '2019-06-21',
  dueOn: '',
  mode: 'total',
  gross: '1190,00',
  rate: 1900,
  vat: '190,00',
  items: [],
  discount: { type: null, value: null },
  total: '',
  paid: 'open',
  paidOn: '',
  payments: [],
  ...override,
})

describe('vatOf', () => {
  it('takes the VAT out of the gross the way the server does', () => {
    expect(vatOf(119_000, 1900)).toBe(19_000)
    expect(vatOf(119_001, 1900)).toBe(19_000)
    expect(vatOf(107_000, 700)).toBe(7_000)
    expect(vatOf(50_000, 0)).toBe(0)
  })
})

describe('importPayload', () => {
  it('sends the gross and the rate, and leaves the VAT to the server while it matches', () => {
    expect(importPayload(state())).toEqual({ number: '2019-0114', issued_on: '2019-06-21', due_on: null, total: 119_000, vat_rate: 1900 })
  })

  it('sends one tax line for a VAT amount that was edited', () => {
    expect(importPayload(state({ vat: '190,01' })).tax_lines).toEqual([{ rate: 1900, net: 99_999, vat: 19_001 }])
  })

  it('books a paid invoice on the day of payment', () => {
    expect(importPayload(state({ paid: 'paid', paidOn: '2019-07-02' }))).toMatchObject({ paid_on: '2019-07-02' })
  })

  it('books each payment of a partly paid invoice', () => {
    const payload = importPayload(state({ paid: 'partial', payments: [{ paidOn: '2019-07-02', amount: '500,00' }, { paidOn: '2019-08-01', amount: '200' }] }))

    expect(payload.payments).toEqual([{ amount: 50_000, paid_on: '2019-07-02' }, { amount: 20_000, paid_on: '2019-08-01' }])
    expect(payload).not.toHaveProperty('paid_on')
  })

  it('sends nothing about payments for an open invoice', () => {
    const payload = importPayload(state({ paid: 'open', paidOn: '2019-07-02', payments: [{ paidOn: '2019-07-02', amount: '1' }] }))

    expect(payload).not.toHaveProperty('paid_on')
    expect(payload).not.toHaveProperty('payments')
  })

  it('takes the total from the paper when positions are given', () => {
    const payload = importPayload(state({ mode: 'items', total: '1190,01', items: [{ title: 'Fotos', description: null, quantity: 1, unit_price: 100_000, discount_type: null, discount_value: null, vat_rate: null }] }))

    expect(payload.total).toBe(119_001)
    expect(payload.items).toHaveLength(1)
    expect(payload).not.toHaveProperty('tax_lines')
  })
})
