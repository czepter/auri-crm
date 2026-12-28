import { dayMonth, daysUntil, isoDate, shortDate } from '@/admin/lib/dates'
import { formatEurosRounded } from '@/lib/money'
import { quoteTitle } from '@/admin/lib/quoteDisplay'
import { grossTotal } from '@/admin/lib/quoteSummary'
import type { ComposerTranslation } from 'vue-i18n'

type Translate = (key: string, named?: Record<string, unknown>, plural?: number) => string

export type PlannedReminder = { at: string; mode: string } | null

export type QuoteBannerData = {
  tone: 'accent' | 'ok' | 'late' | 'neutral'
  title: string
  detail: string | null
}

function addDays(ymd: string, days: number): string {
  const date = new Date(`${ymd}T12:00:00`)
  date.setDate(date.getDate() + days)

  return isoDate(date)
}

function parseToday(today: string): Date {
  return new Date(`${today}T12:00:00`)
}

export function canExtendValidity(
  quote: Pick<App.Quotes.Data.QuoteData, 'status' | 'validUntil' | 'imported'>,
  canManageQuotes: boolean,
  today = isoDate(new Date()),
): boolean {
  if (!canManageQuotes || quote.imported || quote.status !== 'sent') return false

  const current = quote.validUntil?.slice(0, 10) ?? null

  return current === null || current >= today
}

export function extendValidityMinDate(
  quote: Pick<App.Quotes.Data.QuoteData, 'validUntil'>,
  today = isoDate(new Date()),
): string {
  const current = quote.validUntil?.slice(0, 10) ?? null

  if (!current || current < today) return today

  return addDays(current, 1)
}

export function extendValidityPreset(
  quote: Pick<App.Quotes.Data.QuoteData, 'validUntil'>,
  days: number,
  today = isoDate(new Date()),
): string {
  const current = quote.validUntil?.slice(0, 10) ?? null
  const base = current && current >= today ? current : today

  return addDays(base, days)
}

export function quoteHeadline(
  quote: Pick<App.Quotes.Data.QuoteData, 'status' | 'validUntil' | 'net' | 'vatAmount' | 'vatMode' | 'isAddendum' | 'predecessorNumber' | 'number'>,
  t: Translate,
  today = isoDate(new Date()),
): string {
  const amount = formatEurosRounded(grossTotal(quote))

  switch (quote.status) {
    case 'sent': {
      const ymd = quote.validUntil?.slice(0, 10) ?? null
      if (!ymd) return t('quotes.headlineWaiting', { amount })

      const left = daysUntil(ymd, parseToday(today))
      if (left < 0) return t('quotes.headlineExpiredSince', { amount, date: shortDate(`${ymd}T12:00:00`) })

      return t('quotes.headlineWaitingDays', { amount, count: left }, left)
    }
    case 'accepted':
      return t('quotes.headlineAccepted', { amount })
    case 'expired':
      return t('quotes.headlineExpired', { amount })
    case 'superseded':
      return t('quotes.headlineSuperseded', { title: quoteTitle(quote, t as ComposerTranslation) })
    default:
      return quoteTitle(quote, t as ComposerTranslation)
  }
}

export function quoteBanner(
  quote: Pick<App.Quotes.Data.QuoteData, 'status' | 'validUntil' | 'acceptedAt' | 'acceptedVia'>,
  views: Pick<App.Documents.Data.DocumentViewData, 'viewedAt' | 'counts'>[],
  plannedReminder: PlannedReminder,
  t: Translate,
  today = isoDate(new Date()),
): QuoteBannerData | null {
  const ymd = quote.validUntil?.slice(0, 10) ?? null

  if (quote.status === 'sent') {
    const counting = views.filter((v) => v.counts)
    const latest = counting.map((v) => v.viewedAt).sort().pop() ?? null
    const expired = ymd !== null && ymd < today

    const title = expired
      ? t('documentState.expiredSince', { date: shortDate(`${ymd}T12:00:00`) })
      : latest
        ? t('quotes.bannerOpened', { date: dayMonth(latest) })
        : t('quotes.bannerNotOpened')

    const parts: string[] = []
    if (!expired && plannedReminder) {
      const date = dayMonth(plannedReminder.at)
      parts.push(
        plannedReminder.mode === 'auto'
          ? t('quotes.bannerReminderAuto', { date })
          : t('quotes.bannerReminderDraft', { date }),
      )
    }
    if (!expired && ymd) {
      parts.push(t('quotes.bannerValidUntil', { date: shortDate(`${ymd}T12:00:00`) }))
    }

    return {
      tone: expired ? 'late' : 'accent',
      title,
      detail: parts.length ? parts.join(' ') : null,
    }
  }

  if (quote.status === 'accepted') {
    const date = quote.acceptedAt ? shortDate(quote.acceptedAt) : null
    const key = quote.acceptedVia === 'staff'
      ? 'documentState.acceptedByStudio'
      : quote.acceptedVia === 'deep_link' || quote.acceptedVia === 'sign_in' || quote.acceptedVia === 'share_link'
        ? 'documentState.acceptedByClient'
        : 'documentState.accepted'

    return {
      tone: 'ok',
      title: date ? t(key, { date }) : t('quotesOverview.accepted'),
      detail: null,
    }
  }

  if (quote.status === 'expired') {
    return {
      tone: 'late',
      title: ymd ? t('documentState.expiredSince', { date: shortDate(`${ymd}T12:00:00`) }) : t('documentState.expired'),
      detail: null,
    }
  }

  if (quote.status === 'superseded') {
    return {
      tone: 'neutral',
      title: t('documentState.superseded'),
      detail: null,
    }
  }

  return null
}

export function orderQuoteTimeline(
  entries: App.Documents.Data.TimelineEntryData[],
  hideFollowUp: boolean,
): App.Documents.Data.TimelineEntryData[] {
  const past = entries.filter((entry) => !entry.next).reverse()
  const planned = entries.filter((entry) => entry.next && (!hideFollowUp || entry.kind !== 'followUp'))

  return [...past, ...planned]
}
