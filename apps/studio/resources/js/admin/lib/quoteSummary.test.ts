import { describe, expect, it } from 'vitest'
import { formatEuros } from '@/lib/money'
import { grossTotal, summaryRows, topLines } from './quoteSummary'

const line = (title: string, netTotal: number) => ({ title, netTotal })

describe('topLines', () => {
  it('takes the three largest by net total and counts the rest', () => {
    const result = topLines([
      line('Anfahrt', 0),
      line('Reportage', 189000),
      line('Buch', 34200),
      line('Zweitfotograf', 49000),
      line('USB', 4900),
    ])

    expect(result.shown.map((item) => item.title)).toEqual(['Reportage', 'Zweitfotograf', 'Buch'])
    expect(result.rest).toBe(2)
  })

  it('counts no rest when everything fits', () => {
    const result = topLines([line('Reportage', 189000), line('Buch', 34200)])

    expect(result.shown).toHaveLength(2)
    expect(result.rest).toBe(0)
  })

  it('sorts an included line last rather than dropping it', () => {
    const result = topLines([line('Anfahrt', 0), line('Reportage', 189000)], 2)

    expect(result.shown.map((item) => item.title)).toEqual(['Reportage', 'Anfahrt'])
  })

  it('leaves the given array untouched', () => {
    const items = [line('a', 1), line('b', 2)]
    topLines(items)

    expect(items.map((item) => item.title)).toEqual(['a', 'b'])
  })
})

describe('grossTotal', () => {
  it('adds VAT only in standard mode', () => {
    expect(grossTotal({ net: 1000, vatAmount: 190, vatMode: 'standard' })).toBe(1190)
    expect(grossTotal({ net: 1000, vatAmount: 0, vatMode: 'small_business' })).toBe(1000)
  })
})

describe('summaryRows', () => {
  const quote = (overrides: Partial<App.Quotes.Data.QuoteData>) => ({
    hourlyRate: null,
    status: 'sent',
    vatMode: 'standard',
    total: 170000,
    discountAmount: 0,
    net: 170000,
    vatAmount: 32300,
    vatLines: [{ rate: 1900, net: 170000, vat: 32300 }],
    ...overrides,
  }) as App.Quotes.Data.QuoteData
  const values = (overrides: Partial<App.Quotes.Data.QuoteData>) =>
    summaryRows(quote(overrides)).map((row) => [row.label, row.value])
  const standard = [
    ['quotes.net', formatEuros(170000)],
    ['quotes.vat', formatEuros(32300)],
    ['quotes.total', formatEuros(202300)],
  ]

  it('shows net for an unaccepted slider quote', () => {
    expect(values({ hourlyRate: 17000, total: 0 })).toEqual(standard)
  })

  it('shows net as total for an unaccepted slider quote under § 19', () => {
    expect(values({ hourlyRate: 17000, total: 0, vatMode: 'small_business', vatAmount: 0, vatLines: [] }))
      .toEqual([['quotes.total', formatEuros(170000)]])
  })

  it('keeps total based rows for classic and accepted slider quotes', () => {
    const discounted = [
      ['quotes.subtotal', formatEuros(180000)],
      ['quotes.discount', `−${formatEuros(10000)}`],
      ...standard,
    ]

    expect(values({ total: 180000, discountAmount: 10000 })).toEqual(discounted)
    expect(values({ hourlyRate: 17000, status: 'accepted', total: 180000, discountAmount: 10000 })).toEqual(discounted)
  })
})
