import type { ChipTone } from '@/ui/page/Chip.vue'
import { dayMonth } from '@/admin/lib/dates'

type Translate = (key: string, named?: Record<string, unknown>, plural?: number) => string

const TONES: Record<string, ChipTone> = {
  draft: 'neutral',
  sent: 'info',
  valid: 'info',
  shared: 'info',
  open: 'info',
  partial: 'warn',
  accepted: 'success',
  signed: 'success',
  submitted: 'success',
  closed: 'success',
  paid: 'success',
  overdue: 'danger',
  expired: 'danger',
  superseded: 'neutral',
  cancelled: 'neutral',
}

const UNOPENED_ELIGIBLE = new Set(['sent', 'valid', 'shared', 'open', 'partial', 'overdue'])

export function documentTone(doc: Pick<App.Crm.Data.CaseDocumentData, 'status'>): ChipTone {
  return TONES[doc.status] ?? 'neutral'
}

export function documentStatusLabel(doc: Pick<App.Crm.Data.CaseDocumentData, 'status'>, t: Translate): string {
  return t(`project.documentStatus.${doc.status}`)
}

export function formatOpened(
  doc: Pick<App.Crm.Data.CaseDocumentData, 'status' | 'viewedAt' | 'lastViewedAt' | 'viewCount'>,
  t: Translate,
): string | null {
  const at = doc.lastViewedAt ?? doc.viewedAt

  if (at && doc.viewCount > 0) {
    const date = dayMonth(at)

    return doc.viewCount > 1
      ? t('project.documentOpenedCount', { date, count: doc.viewCount })
      : t('project.documentOpened', { date })
  }

  return UNOPENED_ELIGIBLE.has(doc.status) ? t('project.documentNotOpened') : null
}

export function documentMeta(
  doc: Pick<App.Crm.Data.CaseDocumentData, 'kind' | 'status' | 'viewedAt' | 'lastViewedAt' | 'viewCount' | 'answeredCount' | 'questionCount'>,
  t: Translate,
): string | null {
  const parts: string[] = []

  if (doc.kind === 'questionnaire' && doc.questionCount !== null && doc.questionCount > 0) {
    parts.push(t('project.questionnaireProgress', { answered: doc.answeredCount ?? 0, total: doc.questionCount }))
  }

  const opened = formatOpened(doc, t)
  if (opened) parts.push(opened)

  return parts.length ? parts.join(', ') : null
}
