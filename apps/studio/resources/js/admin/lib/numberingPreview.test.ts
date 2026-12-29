import { describe, expect, it } from 'vitest'
import { formatGermanList, liveNumberPreview, lockedRanges, orderNumberRanges } from './numberingPreview'

const ranges: App.Settings.Data.NumberRangeData[] = [
  {
    id: 'nr-credit',
    documentType: 'credit_note',
    documentTypeLabel: 'Gutschrift',
    prefix: 'GS',
    resetRule: 'yearly',
    startingCounter: 1,
    canSetStartingCounter: true,
    nextNumberPreview: 'GS-2026-0001',
  },
  {
    id: 'nr-invoice',
    documentType: 'invoice',
    documentTypeLabel: 'Rechnung',
    prefix: 'RE',
    resetRule: 'yearly',
    startingCounter: 1,
    canSetStartingCounter: false,
    nextNumberPreview: 'RE-2026-0042',
  },
  {
    id: 'nr-quote',
    documentType: 'quote',
    documentTypeLabel: 'Angebot',
    prefix: 'AN',
    resetRule: 'yearly',
    startingCounter: 1,
    canSetStartingCounter: false,
    nextNumberPreview: 'AN-2026-0005',
  },
]

describe('numberingPreview (818-D2)', () => {
  it('orders ranges as quote, invoice, credit note and identifies locked ranges', () => {
    const ordered = orderNumberRanges(ranges)
    expect(ordered.map((r) => r.documentType)).toEqual(['quote', 'invoice', 'credit_note'])

    const locked = lockedRanges(ordered)
    expect(locked.map((r) => r.documentTypeLabel)).toEqual(['Angebot', 'Rechnung'])
    expect(formatGermanList(locked.map((r) => r.documentTypeLabel))).toBe('Angebot und Rechnung')
    expect(formatGermanList(['Angebot', 'Rechnung', 'Gutschrift'])).toBe('Angebot, Rechnung und Gutschrift')
  })

  it('computes live preview for editable and locked ranges without mutating sequence numbers', () => {
    const invoice = ranges[1]
    const credit = ranges[0]

    expect(liveNumberPreview(invoice, { prefix: 'INV', reset_rule: 'yearly', starting_counter: 1 }, 2026)).toBe('INV-2026-0042')
    expect(liveNumberPreview(credit, { prefix: 'GS', reset_rule: 'yearly', starting_counter: 10 }, 2026)).toBe('GS-2026-0010')
    expect(liveNumberPreview(credit, { prefix: 'GS', reset_rule: 'continuous', starting_counter: 10 }, 2026)).toBe('GS-0010')
  })
})
