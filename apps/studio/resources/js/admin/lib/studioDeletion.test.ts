import { describe, expect, it } from 'vitest'
import { canSubmitDeletionCode, deletionSummarySentence } from './studioDeletion'

describe('studioDeletion (818-D4)', () => {
  it('formats accurate German counts including invoices, projects, and galleries', () => {
    const text = deletionSummarySentence({
      projects: 1,
      invoices: 3,
      contacts: 5,
      galleries: 2,
      files: 12,
    })

    expect(text).toContain('1 Projekt')
    expect(text).toContain('3 Rechnungen')
    expect(text).toContain('2 Galerien')
    expect(text).toContain('5 Kontakte')
    expect(text).toContain('12 Dateien')
    expect(text).not.toContain('·')
  })

  it('handles singular and zero counts cleanly', () => {
    const text = deletionSummarySentence({
      projects: 0,
      invoices: 1,
      contacts: 1,
      galleries: 1,
      files: 1,
    })

    expect(text).toContain('0 Projekte')
    expect(text).toContain('1 Rechnung')
    expect(text).toContain('1 Galerie')
    expect(text).toContain('1 Kontakt')
    expect(text).toContain('1 Datei')
  })

  it('requires a complete 6-digit numeric code and idle submission state', () => {
    expect(canSubmitDeletionCode([], false)).toBe(false)
    expect(canSubmitDeletionCode(['1', '2', '3', '4', '5'], false)).toBe(false)
    expect(canSubmitDeletionCode(['1', '2', 'a', '4', '5', '6'], false)).toBe(false)
    expect(canSubmitDeletionCode(['1', '2', '3', '4', '5', '6'], true)).toBe(false)
    expect(canSubmitDeletionCode(['1', '2', '3', '4', '5', '6'], false)).toBe(true)
  })
})
