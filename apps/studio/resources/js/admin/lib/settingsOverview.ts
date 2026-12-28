export type OverviewMissingItem = {
  key: string
  href: string
  fields: string[]
  blocks: string
}

export type OverviewAreas = {
  general: {
    href: string
    displayName: string | null
    city: string | null
    vatMode: string | null
    vatRate: number
  }
  email: {
    href: string
    fromAddress: string | null
    replyMissing: boolean
    clientsEnabled: boolean
  }
  payment: {
    href: string
    paymentTermDays: number
    ibanPresent: boolean
    stripeEnabled: boolean
    stripeMode: string | null
  }
  layout: {
    href: string
    documentLayout: string | null
  }
  numbering: {
    href: string
    nextInvoiceNumber: string | null
    nextQuoteNumber: string | null
    nextCreditNoteNumber: string | null
  }
  portal: {
    href: string
    open: boolean
    acceptQuotesEnabled: boolean
    paymentStatusEnabled: boolean
    messagingMode: string
  }
  portalContact: {
    href: string
    configured: boolean
    name: string | null
  }
  imprintTerms: {
    href: string
    impressum: boolean
    datenschutz: boolean
    agb: boolean
    widerruf: boolean
  }
  stages: {
    href: string
    activeStageCount: number
    projectTypeCount: number
  }
  contracts: {
    href: string
    mode: string
    templateCount: number
  }
  packages: {
    href: string
    activeCount: number
  }
  templates: {
    href: string
    documentCount: number
    formCount: number
    taskCount: number
    galleryPresetCount: number
  }
  workflows: {
    href: string
    activeCount: number
    totalCount: number
    paused: boolean
  }
  retention: {
    href: string
    months: number | null
  }
  telegram: {
    href: string
    enabled: boolean
    connectedCount: number
  }
  export: {
    href: string
    latestStatus: string | null
  }
  ai: {
    href: string
    enabled: boolean
  }
  audit: {
    href: string
    available: boolean
  }
  deletion: {
    href: string
    available: boolean
    scheduledAt: string | null
    deletionDate: string | null
  }
}

export type OverviewTeamSummary = {
  href: string
  memberCount: number
  pendingInvitationCount: number
  expiringInvitationCount: number
}

export type OverviewSettingsLinks = {
  stages?: boolean
  templates?: boolean
} | null | undefined

export type OverviewBadge = {
  label: string
  tone: 'warn' | 'danger'
}

export type OverviewRow = {
  key: string
  href: string
  title: string
  summary: string
  badge?: OverviewBadge
  keywords: string[]
}

export type OverviewGroup = {
  key: 'studioBilling' | 'portalFlow' | 'dataInterfaces'
  title: string
  rows: OverviewRow[]
}

const LAYOUT_LABELS: Record<string, string> = {
  classic: 'Klassisch',
  minimal: 'Minimal',
  letter: 'Brief',
  header_band: 'Kopfband',
  structured: 'Struktur',
  letterhead: 'Briefkopf',
}

const MISSING_KEYWORDS: Record<string, string[]> = {
  bank: ['bank', 'bankverbindung', 'iban', 'bic', 'kontoinhaber', 'zahlung', 'rechnung'],
  widerruf: ['widerruf', 'widerrufsbelehrung', 'rechtliches', 'impressum', 'agb', 'angebot'],
  legal_entity: ['firma', 'firmierung', 'rechtsform', 'vertretung', 'adresse', 'anschrift', 'allgemein', 'geschäftsdaten', 'angebot'],
  tax: ['steuer', 'steuernummer', 'ust', 'umsatzsteuer', 'ust-idnr', 'finanzamt', 'rechnung'],
  register: ['handelsregister', 'register', 'registergericht', 'hrb', 'hra', 'rechnung'],
}

export function missingHeadlineKey(missing: OverviewMissingItem[]): 'missing' | 'complete' {
  return missing.length > 0 ? 'missing' : 'complete'
}

function countLabel(count: number, singular: string, plural: string): string {
  return `${count.toLocaleString('de-DE')} ${count === 1 ? singular : plural}`
}

function legalSummary(imprintTerms: OverviewAreas['imprintTerms']): string {
  const present: string[] = []
  if (imprintTerms.impressum) present.push('Impressum')
  if (imprintTerms.datenschutz) present.push('Datenschutz')
  if (imprintTerms.agb) present.push('AGB')
  if (imprintTerms.widerruf) present.push('Widerruf')

  if (present.length === 0) return 'Noch nichts hinterlegt'
  if (present.length === 1) return `${present[0]} hinterlegt`
  return `${present.slice(0, -1).join(', ')} und ${present[present.length - 1]} hinterlegt`
}

function formatIsoDate(isoDate: string | null): string | null {
  if (!isoDate) return null
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(isoDate)
  if (!match) return isoDate
  return `${match[3]}.${match[2]}.${match[1]}`
}

export function buildSettingsOverviewGroups(
  areas: OverviewAreas,
  team: OverviewTeamSummary,
  settingsLinks?: OverviewSettingsLinks,
): OverviewGroup[] {
  const generalParts = [areas.general.displayName, areas.general.city].filter(Boolean)
  const paymentParts = [`Zahlungsziel ${areas.payment.paymentTermDays} Tage`]
  if (areas.payment.stripeEnabled) {
    paymentParts.push(areas.payment.stripeMode === 'live' ? 'Stripe Live' : 'Stripe Test')
  }

  const portalSummary = !areas.portal.open
    ? 'Geschlossen'
    : areas.portal.acceptQuotesEnabled
      ? 'Offen, Kunden können Angebote annehmen'
      : 'Offen'

  const contractSummary = areas.contracts.mode === 'off'
    ? 'Ausgeschaltet'
    : countLabel(areas.contracts.templateCount, 'Vorlage', 'Vorlagen')

  const totalTemplates =
    areas.templates.documentCount
    + areas.templates.formCount
    + areas.templates.taskCount
    + areas.templates.galleryPresetCount

  const workflowSummary = areas.workflows.paused
    ? 'Pausiert'
    : `${areas.workflows.activeCount} von ${areas.workflows.totalCount} aktiv`

  const telegramSummary = areas.telegram.connectedCount > 0
    ? `${areas.telegram.connectedCount} verknüpft`
    : areas.telegram.enabled
      ? 'Nicht verbunden'
      : 'Nicht eingerichtet'

  const exportSummary = areas.export.latestStatus === 'ready'
    ? 'Archiv bereit'
    : areas.export.latestStatus === 'building'
      ? 'Wird erstellt'
      : areas.export.latestStatus === 'failed'
        ? 'Letzter Export fehlgeschlagen'
        : ''

  const deletionDate = formatIsoDate(areas.deletion.deletionDate)

  const studioBillingRows: OverviewRow[] = [
    {
      key: 'general',
      href: areas.general.href,
      title: 'Allgemein',
      summary: generalParts.join(', '),
      keywords: ['allgemein', 'studio', 'name', 'marke', 'logo', 'akzentfarbe', 'schrift', 'adresse', 'anschrift', 'stadt', 'steuer', 'steuernummer', 'ust', 'umsatzsteuer', 'kleinunternehmer', 'handelsregister', 'anrede', 'zeitzone', 'arbeitstage'],
    },
    {
      key: 'email',
      href: areas.email.href,
      title: 'E-Mail',
      summary: areas.email.fromAddress ? `Versand über ${areas.email.fromAddress}` : 'Kein Absender hinterlegt',
      badge: areas.email.replyMissing ? { label: 'Antwort-an fehlt', tone: 'warn' } : undefined,
      keywords: ['email', 'e-mail', 'mail', 'absender', 'antwort', 'signatur', 'bcc', 'blindkopie', 'versand'],
    },
    {
      key: 'payment',
      href: areas.payment.href,
      title: 'Zahlung',
      summary: paymentParts.join(', '),
      badge: !areas.payment.ibanPresent ? { label: 'IBAN fehlt', tone: 'warn' } : undefined,
      keywords: ['zahlung', 'bank', 'bankverbindung', 'iban', 'bic', 'kontoinhaber', 'zahlungsziel', 'anzahlung', 'stripe', 'karte', 'erinnerung'],
    },
    {
      key: 'layout',
      href: areas.layout.href,
      title: 'Layout',
      summary: LAYOUT_LABELS[areas.layout.documentLayout ?? ''] ?? '',
      keywords: ['layout', 'belege', 'briefkopf', 'pdf', 'klassisch', 'minimal', 'kopfband', 'dokumente'],
    },
    {
      key: 'numbering',
      href: areas.numbering.href,
      title: 'Nummernkreise',
      summary: areas.numbering.nextInvoiceNumber ? `Nächste Rechnung ${areas.numbering.nextInvoiceNumber}` : '',
      keywords: ['nummernkreise', 'nummer', 'präfix', 'startwert', 'zähler', 'rechnung', 'angebot', 'gutschrift'],
    },
  ]

  const portalFlowRows: OverviewRow[] = [
    {
      key: 'portal',
      href: areas.portal.href,
      title: 'Portal',
      summary: portalSummary,
      badge: !areas.portal.open ? { label: 'Geschlossen', tone: 'warn' } : undefined,
      keywords: ['portal', 'kundenportal', 'begrüßung', 'freigaben', 'angebote', 'nachrichten', 'wartung', 'schließen'],
    },
    {
      key: 'portalContact',
      href: areas.portalContact.href,
      title: 'Portal-Kontakt',
      summary: areas.portalContact.name ?? (areas.portalContact.configured ? 'Hinterlegt' : 'Studioname'),
      keywords: ['kontakt', 'ansprechpartner', 'telefon', 'erreichbarkeit', 'avatar', 'bild', 'portal'],
    },
    {
      key: 'imprintTerms',
      href: areas.imprintTerms.href,
      title: 'Impressum & AGB',
      summary: legalSummary(areas.imprintTerms),
      badge: !areas.imprintTerms.widerruf ? { label: 'Widerruf fehlt', tone: 'warn' } : undefined,
      keywords: ['impressum', 'agb', 'datenschutz', 'widerruf', 'widerrufsbelehrung', 'rechtliches', 'rechtstexte'],
    },
    ...(settingsLinks?.stages !== false
      ? [{
          key: 'stages',
          href: areas.stages.href,
          title: 'Stufen & Projekttypen',
          summary: `${countLabel(areas.stages.activeStageCount, 'Stufe', 'Stufen')}, ${countLabel(areas.stages.projectTypeCount, 'Projekttyp', 'Projekttypen')}`,
          keywords: ['stufen', 'projekttypen', 'pipeline', 'anfragen', 'board', 'phasen'],
        }]
      : []),
    {
      key: 'contracts',
      href: areas.contracts.href,
      title: 'Verträge',
      summary: contractSummary,
      keywords: ['verträge', 'vertrag', 'unterschrift', 'vorlagen'],
    },
    {
      key: 'packages',
      href: areas.packages.href,
      title: 'Pakete',
      summary: `${areas.packages.activeCount} aktiv`,
      keywords: ['pakete', 'leistungen', 'preise', 'katalog'],
    },
    ...(settingsLinks?.templates !== false
      ? [{
          key: 'templates',
          href: areas.templates.href,
          title: 'Vorlagen',
          summary: countLabel(totalTemplates, 'Vorlage', 'Vorlagen'),
          keywords: ['vorlagen', 'dokumente', 'fragebogen', 'aufgaben', 'galerie', 'galerie-vorlagen', 'wasserzeichen'],
        }]
      : []),
    {
      key: 'workflows',
      href: areas.workflows.href,
      title: 'Workflows',
      summary: workflowSummary,
      badge: areas.workflows.paused ? { label: 'Pausiert', tone: 'warn' as const } : undefined,
      keywords: ['workflows', 'automation', 'automatisierung', 'regeln', 'erinnerung'],
    },
    {
      key: 'team',
      href: team.href,
      title: 'Team',
      summary: countLabel(team.memberCount, 'Person im Studio', 'Personen im Studio'),
      badge: team.expiringInvitationCount > 0
        ? { label: countLabel(team.expiringInvitationCount, 'Einladung läuft ab', 'Einladungen laufen ab'), tone: 'warn' }
        : undefined,
      keywords: ['team', 'mitarbeiter', 'rollen', 'rechte', 'einladung', 'inhaber', 'admin', 'manager'],
    },
  ]

  const dataInterfacesRows: OverviewRow[] = [
    {
      key: 'retention',
      href: areas.retention.href,
      title: 'Aufbewahrung',
      summary: areas.retention.months ? `${areas.retention.months} Monate` : '',
      keywords: ['aufbewahrung', 'löschfrist', 'dsgvo', 'datenschutz', 'anonymisieren', 'bereinigen'],
    },
    {
      key: 'telegram',
      href: areas.telegram.href,
      title: 'Telegram',
      summary: telegramSummary,
      keywords: ['telegram', 'bot', 'benachrichtigungen', 'nachrichten'],
    },
    {
      key: 'export',
      href: areas.export.href,
      title: 'Export',
      summary: exportSummary,
      keywords: ['export', 'archiv', 'sicherung', 'backup', 'dsgvo', 'daten'],
    },
    {
      key: 'ai',
      href: areas.ai.href,
      title: 'KI',
      summary: areas.ai.enabled ? 'Eingeschaltet' : 'Ausgeschaltet',
      keywords: ['ki', 'ai', 'entwürfe', 'anthropic', 'openai', 'schlüssel', 'api'],
    },
    ...(areas.audit.available
      ? [{
          key: 'audit',
          href: areas.audit.href,
          title: 'Protokoll',
          summary: '',
          keywords: ['protokoll', 'audit', 'verlauf', 'log'],
        }]
      : []),
    ...(areas.deletion.available
      ? [{
          key: 'deletion',
          href: areas.deletion.href,
          title: 'Studio löschen',
          summary: deletionDate ? `Vorgemerkt für ${deletionDate}` : '',
          badge: areas.deletion.scheduledAt ? { label: 'Vorgemerkt', tone: 'danger' as const } : undefined,
          keywords: ['studio', 'löschen', 'konto', 'entfernen', 'beenden'],
        }]
      : []),
  ]

  return [
    { key: 'studioBilling', title: 'Studio und Abrechnung', rows: studioBillingRows },
    { key: 'portalFlow', title: 'Portal und Ablauf', rows: portalFlowRows },
    { key: 'dataInterfaces', title: 'Daten und Schnittstellen', rows: dataInterfacesRows },
  ]
}

export function filterSettingsOverview(
  missing: OverviewMissingItem[],
  groups: OverviewGroup[],
  rawQuery: string,
): { missing: OverviewMissingItem[]; groups: OverviewGroup[] } {
  const query = rawQuery.trim().toLowerCase()
  if (!query) return { missing, groups }

  const filteredMissing = missing.filter((item) => {
    const terms = [item.key, item.href, ...item.fields, ...(MISSING_KEYWORDS[item.key] ?? [])]
    return terms.some((term) => term.toLowerCase().includes(query))
  })

  const filteredGroups = groups
    .map((group) => ({
      ...group,
      rows: group.rows.filter((row) => {
        const terms = [row.title, row.summary, row.badge?.label ?? '', ...row.keywords]
        return terms.some((term) => term.toLowerCase().includes(query))
      }),
    }))
    .filter((group) => group.rows.length > 0)

  return { missing: filteredMissing, groups: filteredGroups }
}
