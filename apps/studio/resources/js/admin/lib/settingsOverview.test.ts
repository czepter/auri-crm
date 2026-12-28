import { describe, expect, it } from 'vitest'
import {
  buildSettingsOverviewGroups,
  filterSettingsOverview,
  missingHeadlineKey,
  type OverviewAreas,
  type OverviewMissingItem,
  type OverviewTeamSummary,
} from './settingsOverview'

function sampleAreas(overrides: Partial<OverviewAreas> = {}): OverviewAreas {
  return {
    general: { href: '/einstellungen/allgemein', displayName: 'Nordlicht Fotografie', city: 'Jena', vatMode: 'regular', vatRate: 1900 },
    email: { href: '/einstellungen/email', fromAddress: 'hallo@example.com', replyMissing: false, clientsEnabled: true },
    payment: { href: '/einstellungen/zahlung', paymentTermDays: 14, ibanPresent: false, stripeEnabled: false, stripeMode: 'test' },
    layout: { href: '/einstellungen/layout', documentLayout: 'classic' },
    numbering: { href: '/einstellungen/nummernkreise', nextInvoiceNumber: 'RE-2026-0042', nextQuoteNumber: 'AN-2026-0005', nextCreditNoteNumber: 'GS-2026-0001' },
    portal: { href: '/einstellungen/portal', open: true, acceptQuotesEnabled: true, paymentStatusEnabled: true, messagingMode: 'booking' },
    portalContact: { href: '/einstellungen/portal/kontakt', configured: true, name: 'Lena Licht' },
    imprintTerms: { href: '/einstellungen/impressum-agb', impressum: true, datenschutz: true, agb: true, widerruf: false },
    stages: { href: '/auftraege/einstellungen/stufen', activeStageCount: 4, projectTypeCount: 3 },
    contracts: { href: '/einstellungen/vertraege', mode: 'on_demand', templateCount: 2 },
    packages: { href: '/pakete', activeCount: 3 },
    templates: { href: '/vorlagen', documentCount: 4, formCount: 2, taskCount: 5, galleryPresetCount: 1 },
    workflows: { href: '/workflows', activeCount: 2, totalCount: 5, paused: false },
    retention: { href: '/einstellungen/aufbewahrung', months: 24 },
    telegram: { href: '/einstellungen/telegram', enabled: false, connectedCount: 0 },
    export: { href: '/einstellungen/export', latestStatus: null },
    ai: { href: '/einstellungen/ki', enabled: false },
    audit: { href: '/einstellungen/protokoll', available: true },
    deletion: { href: '/einstellungen/studio-loeschen', available: true, scheduledAt: null, deletionDate: null },
    ...overrides,
  }
}

const sampleTeam: OverviewTeamSummary = {
  href: '/team',
  memberCount: 3,
  pendingInvitationCount: 1,
  expiringInvitationCount: 1,
}

describe('settingsOverview (818-D1)', () => {
  it('marks IBAN and Widerruf missing and links every area without middle dots', () => {
    const areas = sampleAreas()
    const missing: OverviewMissingItem[] = [
      { key: 'bank', href: '/einstellungen/zahlung', fields: ['bank_iban'], blocks: 'invoice' },
      { key: 'widerruf', href: '/einstellungen/impressum-agb', fields: ['widerruf'], blocks: 'quote' },
    ]

    expect(missingHeadlineKey(missing)).toBe('missing')

    const groups = buildSettingsOverviewGroups(areas, sampleTeam, { stages: true, templates: true })
    const rows = groups.flatMap((group) => group.rows)
    const byKey = Object.fromEntries(rows.map((row) => [row.key, row]))

    expect(rows.map((row) => row.href)).toContain('/einstellungen/allgemein')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/email')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/zahlung')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/layout')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/nummernkreise')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/portal')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/portal/kontakt')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/impressum-agb')
    expect(rows.map((row) => row.href)).toContain('/auftraege/einstellungen/stufen')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/vertraege')
    expect(rows.map((row) => row.href)).toContain('/pakete')
    expect(rows.map((row) => row.href)).toContain('/vorlagen')
    expect(rows.map((row) => row.href)).toContain('/workflows')
    expect(rows.map((row) => row.href)).toContain('/team')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/aufbewahrung')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/telegram')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/export')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/ki')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/protokoll')
    expect(rows.map((row) => row.href)).toContain('/einstellungen/studio-loeschen')

    expect(byKey.payment.badge?.tone).toBe('warn')
    expect(byKey.imprintTerms.badge?.tone).toBe('warn')
    expect(byKey.numbering.summary).toContain('RE-2026-0042')

    for (const row of rows) {
      expect(row.summary).not.toContain('·')
    }
  })

  it('filters missing items and area rows by German keywords like IBAN, USt, and Logo', () => {
    const areas = sampleAreas()
    const missing: OverviewMissingItem[] = [
      { key: 'bank', href: '/einstellungen/zahlung', fields: ['bank_iban'], blocks: 'invoice' },
      { key: 'widerruf', href: '/einstellungen/impressum-agb', fields: ['widerruf'], blocks: 'quote' },
    ]
    const groups = buildSettingsOverviewGroups(areas, sampleTeam, { stages: true, templates: true })

    const ibanResult = filterSettingsOverview(missing, groups, '  iban ')
    expect(ibanResult.missing.map((item) => item.key)).toEqual(['bank'])
    expect(ibanResult.groups.flatMap((g) => g.rows).map((r) => r.key)).toEqual(['payment'])

    const ustResult = filterSettingsOverview(missing, groups, 'USt')
    expect(ustResult.groups.flatMap((g) => g.rows).map((r) => r.key)).toContain('general')

    const logoResult = filterSettingsOverview(missing, groups, 'Logo')
    expect(logoResult.groups.flatMap((g) => g.rows).map((r) => r.key)).toContain('general')

    const noneResult = filterSettingsOverview(missing, groups, 'xyznonexistent')
    expect(noneResult.missing).toEqual([])
    expect(noneResult.groups).toEqual([])
  })

  it('hides owner-only rows when unavailable and reports complete state when nothing is missing', () => {
    const areas = sampleAreas({
      audit: { href: '/einstellungen/protokoll', available: false },
      deletion: { href: '/einstellungen/studio-loeschen', available: false, scheduledAt: null, deletionDate: null },
    })

    expect(missingHeadlineKey([])).toBe('complete')

    const groups = buildSettingsOverviewGroups(areas, sampleTeam, { stages: false, templates: true })
    const keys = groups.flatMap((group) => group.rows).map((row) => row.key)

    expect(keys).not.toContain('audit')
    expect(keys).not.toContain('deletion')
    expect(keys).not.toContain('stages')
  })
})
