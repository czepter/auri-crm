import { dayWithWeekday, daysUntil } from '@/admin/lib/dates'

type Translate = (key: string, named?: Record<string, unknown>, plural?: number) => string

export type Stand = { text: string; tone: 'default' | 'danger' }

const ymd = (iso: string) => iso.slice(0, 10)
const day = (iso: string) => dayWithWeekday(iso) ?? ''
const stand = (parts: (string | null)[], tone: Stand['tone'] = 'default'): Stand => ({ text: parts.filter(Boolean).join(' · '), tone })
const between = (later: string, earlier: string) => Math.round((Date.parse(ymd(later)) - Date.parse(ymd(earlier))) / 86_400_000)

function acceptedKey(via: string | null): string {
  if (via === 'staff') return 'documentState.acceptedByStudio'
  if (via === 'deep_link' || via === 'sign_in' || via === 'share_link') return 'documentState.acceptedByClient'

  return 'documentState.accepted'
}

export function quoteStand(
  quote: Pick<App.Quotes.Data.QuoteData, 'status' | 'validUntil' | 'acceptedAt' | 'acceptedVia'>,
  t: Translate,
  today = new Date(),
): Stand | null {
  const left = quote.validUntil ? daysUntil(ymd(quote.validUntil), today) : Number.NaN

  switch (quote.status) {
    case 'sent':
      if (Number.isNaN(left)) return stand([t('documentState.quoteWaiting')])
      if (left < 0) return stand([t('documentState.expiredSince', { date: day(quote.validUntil!) })], 'danger')

      return stand([t('documentState.quoteWaiting'), t('documentState.validUntil', { date: day(quote.validUntil!) }), t('documentState.daysLeft', {}, left)])
    case 'accepted':
      return stand([quote.acceptedAt ? t(acceptedKey(quote.acceptedVia), { date: day(quote.acceptedAt) }) : t('quotesOverview.accepted')])
    case 'expired':
      return stand([quote.validUntil ? t('documentState.expiredSince', { date: day(quote.validUntil) }) : t('documentState.expired')], 'danger')
    case 'superseded':
      return stand([t('documentState.superseded')])
    default:
      return null
  }
}

export function contractStand(
  contract: { status: 'draft' | 'sent' | 'signed'; signers: { signedAt: string | null }[]; signDeadlineOn: string | null },
  t: Translate,
  today = new Date(),
): Stand {
  const total = contract.signers.length

  if (contract.status === 'draft') return stand([t('documentState.contractDraft', {}, total)])

  if (contract.status === 'signed') {
    const last = contract.signers.map((signer) => signer.signedAt).filter((at): at is string => !!at).sort().pop()

    return stand([last ? t('documentState.signedOn', { date: day(last) }) : t('project.contractState.signed')])
  }

  if (!total) return stand([t('project.contractState.sent')])

  const open = contract.signers.filter((signer) => !signer.signedAt).length
  const waiting = t('documentState.awaitingSignatures', { open, total }, total)
  if (!contract.signDeadlineOn) return stand([waiting])

  const left = daysUntil(ymd(contract.signDeadlineOn), today)
  const until = t('documentState.until', { date: day(contract.signDeadlineOn) })

  return left < 0
    ? stand([waiting, until, t('invoicesOverview.overdueDays', {}, -left)], 'danger')
    : stand([waiting, until, t('documentState.daysLeft', {}, left)])
}

export function invoiceStand(
  row: Pick<App.Payments.Data.InvoiceRowData, 'status' | 'dueOn' | 'settledOn' | 'cancelledOn' | 'overdueDays'>,
  t: Translate,
  today = new Date(),
): Stand {
  const due = row.dueOn ? t('documentState.dueOn', { date: day(row.dueOn) }) : null

  switch (row.status) {
    case 'cancelled':
      return stand([row.cancelledOn ? t('documentState.cancelledOn', { date: day(row.cancelledOn) }) : t('invoicesOverview.cancelled')])
    case 'paid': {
      if (!row.settledOn) return stand([t('invoicesOverview.paid')])
      const date = day(row.settledOn)
      const late = row.dueOn ? between(row.settledOn, row.dueOn) : 0

      if (late > 0) return stand([t('documentState.paidLate', { date }, late)])

      return stand([t(row.dueOn ? 'documentState.paidOnTime' : 'documentState.paidOn', { date })])
    }
    case 'overdue': {
      const days = row.overdueDays ?? (row.dueOn ? -daysUntil(ymd(row.dueOn), today) : 0)

      return stand([due, t('invoicesOverview.overdueDays', {}, days)], 'danger')
    }
    default: {
      if (!row.dueOn) return stand([t('invoicesOverview.open')])
      const left = daysUntil(ymd(row.dueOn), today)

      return stand([due, left >= 0 ? t('documentState.daysIn', {}, left) : null])
    }
  }
}
