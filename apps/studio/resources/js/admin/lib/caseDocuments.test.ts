import { describe, expect, it } from 'vitest'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { documentMeta, documentStatusLabel, documentTone, formatOpened } from './caseDocuments'

const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
const t = i18n.global.t

const doc = (over: Partial<App.Crm.Data.CaseDocumentData> = {}): App.Crm.Data.CaseDocumentData => ({
  id: 'doc-1',
  kind: 'quote',
  title: 'AN-2026-5',
  status: 'sent',
  viewedAt: null,
  lastViewedAt: null,
  viewCount: 0,
  href: '/angebote/doc-1',
  answeredCount: null,
  questionCount: null,
  ...over,
})

describe('caseDocuments (AURIC-817 Fallmatrix)', () => {
  it('CD-1: formats a single counted open date without person name or middle dot', () => {
    const item = doc({
      kind: 'quote',
      status: 'sent',
      viewedAt: '2026-12-22T10:00:00+01:00',
      lastViewedAt: '2026-12-22T10:00:00+01:00',
      viewCount: 1,
    })

    expect(documentTone(item)).toBe('info')
    expect(documentStatusLabel(item, t)).toBe('Gesendet')
    expect(formatOpened(item, t)).toBe('Geöffnet am 22.12.')
    expect(documentMeta(item, t)).toBe('Geöffnet am 22.12.')
    expect(documentMeta(item, t)).not.toContain('·')
  })

  it('CD-2: includes view count when opened multiple times', () => {
    const item = doc({
      kind: 'quote',
      status: 'sent',
      viewedAt: '2026-12-21T09:00:00+01:00',
      lastViewedAt: '2026-12-24T12:00:00+01:00',
      viewCount: 3,
    })

    expect(formatOpened(item, t)).toBe('Geöffnet am 24.12., 3×')
  })

  it('CD-3: marks sent unopened document as not opened yet', () => {
    const item = doc({ kind: 'quote', status: 'sent', viewedAt: null, lastViewedAt: null, viewCount: 0 })

    expect(formatOpened(item, t)).toBe('Noch nicht geöffnet')
  })

  it('CD-4: omits opened hint on draft documents', () => {
    const item = doc({ kind: 'quote', status: 'draft', viewedAt: null, lastViewedAt: null, viewCount: 0 })

    expect(documentTone(item)).toBe('neutral')
    expect(formatOpened(item, t)).toBeNull()
    expect(documentMeta(item, t)).toBeNull()
  })

  it('CD-5: handles signed contract with open timestamp', () => {
    const item = doc({
      kind: 'contract',
      title: 'Hochzeitsvertrag',
      status: 'signed',
      viewedAt: '2026-12-11T09:00:00+01:00',
      lastViewedAt: '2026-12-11T09:00:00+01:00',
      viewCount: 1,
      href: '/auftraege/p-1/vertrag',
    })

    expect(documentTone(item)).toBe('success')
    expect(documentStatusLabel(item, t)).toBe('Unterschrieben')
    expect(documentMeta(item, t)).toBe('Geöffnet am 11.12.')
  })

  it('CD-6: combines questionnaire progress and open info without middle dots', () => {
    const item = doc({
      kind: 'questionnaire',
      title: 'Fragebogen zum Tagesablauf',
      status: 'shared',
      viewedAt: '2026-12-20T09:00:00+01:00',
      lastViewedAt: '2026-12-20T09:00:00+01:00',
      viewCount: 2,
      answeredCount: 4,
      questionCount: 12,
      href: '/auftraege/p-1/frageboegen',
    })

    expect(documentTone(item)).toBe('info')
    expect(documentStatusLabel(item, t)).toBe('Freigegeben')
    expect(documentMeta(item, t)).toBe('4 von 12 Fragen, Geöffnet am 20.12., 2×')
    expect(documentMeta(item, t)).not.toContain('·')
  })

  it('CD-7: marks submitted and closed questionnaires as success', () => {
    expect(documentTone(doc({ kind: 'questionnaire', status: 'submitted', answeredCount: 12, questionCount: 12 }))).toBe('success')
    expect(documentTone(doc({ kind: 'questionnaire', status: 'closed' }))).toBe('success')
  })

  it('CD-8: maps invoice statuses to semantic tones', () => {
    expect(documentTone(doc({ kind: 'invoice', status: 'overdue' }))).toBe('danger')
    expect(documentTone(doc({ kind: 'invoice', status: 'paid' }))).toBe('success')
    expect(documentTone(doc({ kind: 'invoice', status: 'partial' }))).toBe('warn')
    expect(documentTone(doc({ kind: 'invoice', status: 'open' }))).toBe('info')
    expect(documentTone(doc({ kind: 'invoice', status: 'cancelled' }))).toBe('neutral')
  })
})
