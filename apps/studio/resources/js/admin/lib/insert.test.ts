import { describe, expect, it } from 'vitest'
import { itemRow, packageRows } from './insert'
import { catalogItemRow } from './packageItem'
import { buildQuotePayload, type QuoteDraft } from '@/admin/components/quote/quotePayload'

const item = { id: 'c', title: 'Buch', description: null, unitPrice: 10_000, netPrice: 10_000, endPrice: 10_700, taxCategory: 'reduced' }
const pkg = { id: 'p', name: 'Paket', items: [{ ...item, id: 'i', quantity: 1, selectable: false, selected: false, outcome: null, hasImage: false }] } as unknown as App.Catalog.Data.PackageData

describe('inserting from the catalog', () => {
  it('keeps the reduced category', () => {
    expect(itemRow(item, false).taxCategory).toBe('reduced')
    expect(catalogItemRow(item).taxCategory).toBe('reduced')
  })

  it('takes the price in the unit of the document', () => {
    expect(itemRow(item, false).unitPrice).toBe('100.00')
    expect(itemRow(item, true).unitPrice).toBe('107.00')
    expect(packageRows(pkg, true)[0].unitPrice).toBe('107.00')
  })
})

describe('buildQuotePayload', () => {
  it('sends the price mode the rows were written in', () => {
    const draft = { pricesIncludeVat: false, rows: [], discount: '', slider: { hourlyRate: '', stages: [] } } as unknown as QuoteDraft

    expect(buildQuotePayload(draft, { canManageCatalog: false }).prices_include_vat).toBe(false)
  })
})
