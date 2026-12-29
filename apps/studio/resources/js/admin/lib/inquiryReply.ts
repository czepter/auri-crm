import { shortDate } from '@/admin/lib/dates'
import type { ChipTone } from '@/ui/page/Chip.vue'

const INQUIRY_TEMPLATE_ORDER = [
  'Zusage mit Kennenlernen',
  'Preisrahmen',
  'Termin vergeben',
]

const DECLINE_TEMPLATE_NAME = 'termin vergeben'

export function isDeclineTemplate(template: Pick<App.Documents.Data.MailTemplateData, 'name'> | null | undefined): boolean {
  if (!template) return false
  const normalized = template.name.trim().toLocaleLowerCase('de')
  return normalized === DECLINE_TEMPLATE_NAME || normalized.startsWith('absage')
}

export function splitInquiryTemplates(templates: App.Documents.Data.MailTemplateData[]) {
  const byName = new Map(templates.map((item) => [item.name.trim().toLocaleLowerCase('de'), item]))
  const primary: App.Documents.Data.MailTemplateData[] = []
  const used = new Set<string>()

  for (const name of INQUIRY_TEMPLATE_ORDER) {
    const match = byName.get(name.toLocaleLowerCase('de'))
    if (match) {
      primary.push(match)
      used.add(match.id)
    }
  }

  const others = templates.filter((item) => !used.has(item.id))

  if (primary.length === 0) {
    return { primary: others.slice(0, 3), others: others.slice(3) }
  }

  return { primary, others }
}

export type DateCheckState = 'open' | 'booked' | 'inquiry' | 'free'

export function classifyDateConflicts(
  date: string | null,
  conflicts: App.Crm.Data.DateConflictData[],
): {
  state: DateCheckState
  formattedDate: string | null
  blocking: App.Crm.Data.DateConflictData[]
  competing: App.Crm.Data.DateConflictData[]
} {
  if (!date) {
    return { state: 'open', formattedDate: null, blocking: [], competing: [] }
  }

  const formattedDate = shortDate(date)
  const blocking = conflicts.filter((conflict) => conflict.booked || conflict.source !== 'shoot')
  const competing = conflicts.filter((conflict) => !conflict.booked && conflict.source === 'shoot')

  if (blocking.length > 0) {
    return { state: 'booked', formattedDate, blocking, competing }
  }

  if (competing.length > 0) {
    return { state: 'inquiry', formattedDate, blocking, competing }
  }

  return { state: 'free', formattedDate, blocking, competing }
}

export function waitingDaysLabel(days: number): string {
  if (days < 1) return 'heute'
  return days === 1 ? '1 Tag' : `${days} Tage`
}

export function waitingTone(days: number, stale: boolean): ChipTone {
  if (days >= 7) return 'danger'
  if (stale || days >= 3) return 'warn'
  return 'neutral'
}

export function waitingHeadline(names: string, days: number, peopleCount: number): string {
  const plural = peopleCount > 1 || /\s(&|und)\s/i.test(names)
  if (days < 1) {
    return `${names}, heute eingegangen`
  }
  const verb = plural ? 'warten' : 'wartet'
  const span = days === 1 ? '1 Tag' : `${days} Tagen`
  return `${names} ${verb} seit ${span}`
}

export function hasUnresolvedMergeField(value: string): boolean {
  return /\{\{[\s\S]*\}\}/.test(value)
}

export type ListNextStep = {
  label: string
  href: string
  primary: boolean
}

export function deriveListNextStep(
  card: App.Crm.Data.LeadCardData,
  queueStep: string | undefined,
  options: { booked: boolean; canManageQuotes: boolean },
): ListNextStep {
  if (options.booked || card.stage === 'booked') {
    return { label: 'Öffnen', href: `/auftraege/${card.id}`, primary: false }
  }

  if (!card.date || queueStep === 'date') {
    return { label: 'Datum erfragen', href: `/anfragen/${card.id}`, primary: false }
  }

  if (queueStep === 'book') {
    return { label: 'Buchen', href: `/anfragen/${card.id}`, primary: true }
  }

  if (queueStep === 'sendQuote') {
    return { label: 'Angebot senden', href: `/anfragen/${card.id}/angebot`, primary: false }
  }

  if (queueStep === 'followUp') {
    return { label: 'Nachfassen', href: `/anfragen/${card.id}`, primary: false }
  }

  if (card.stage !== 'new' && card.value === null && options.canManageQuotes) {
    return { label: 'Angebot erstellen', href: `/angebote/neu?projekt=${card.id}`, primary: false }
  }

  return { label: 'Antworten', href: `/anfragen/${card.id}`, primary: true }
}
