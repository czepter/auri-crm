import { describe, expect, it } from 'vitest'
import { formatEuros } from '@/lib/money'
import { summaryRows } from './quoteSummary'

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
    figures: {
      subtotal: (overrides.net ?? 170000) + (overrides.discountAmount ?? 0),
      gross: (overrides.net ?? 170000) + (overrides.vatAmount ?? 32300),
    },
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
