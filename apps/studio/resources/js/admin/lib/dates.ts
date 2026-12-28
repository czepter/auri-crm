/*
 * Datumsfelder haben zwei Leser: das Feld will YYYY-MM-DD, der
 * Mensch davor will "in 3 Wochen". Beides hier, weil die Fallen (Zeitzone,
 * Monatsende) sonst in jeder Komponente einzeln stehen.
 */

/** YYYY-MM-DD in Ortszeit — sv-SE druckt genau dieses Format, toISOString() rutscht vor 02:00 Uhr auf den Vortag. */
export function isoDate(date: Date): string {
  return date.toLocaleDateString('sv-SE')
}

/** Frist ab einem Tag: Wochen über Tage, Monate über setMonth, damit "3 Mon" auf denselben Kalendertag fällt. */
export function shiftDate(from: Date, span: { weeks?: number; months?: number }): string {
  const date = new Date(from)
  if (span.weeks) date.setDate(date.getDate() + span.weeks * 7)
  if (span.months) date.setMonth(date.getMonth() + span.months)

  return isoDate(date)
}

/** Sieben Tage ab einem YYYY-MM-DD. Mittags geparst, weil new Date('2026-10-19') UTC liest und westlich davon auf den Vortag fällt. */
export function weekFrom(iso: string): string[] {
  return Array.from({ length: 7 }, (_, offset) => {
    const date = new Date(`${iso}T12:00:00`)
    date.setDate(date.getDate() + offset)

    return isoDate(date)
  })
}

/**
 * Tage bis zu einem YYYY-MM-DD. NaN, solange das Feld leer oder halb getippt
 * ist — die Form wird geprüft, weil Date.parse('2026-08-') den Ersten des
 * Monats zurückgibt statt aufzugeben.
 */
export function daysUntil(iso: string, from = new Date()): number {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(iso)) return Number.NaN

  return Math.round((Date.parse(iso) - Date.UTC(from.getFullYear(), from.getMonth(), from.getDate())) / 86_400_000)
}

/** Dasselbe Datum als Abstand: "in 5 Tagen", "in 3 Wochen", "vor 2 Monaten". Leer, wenn nichts Gültiges dasteht. */
export function relativeDate(iso: string, locale: string, from = new Date()): string {
  const days = daysUntil(iso, from)
  if (Number.isNaN(days)) return ''

  const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })
  if (Math.abs(days) < 14) return format.format(days, 'day')
  if (Math.abs(days) < 60) return format.format(Math.round(days / 7), 'week')

  return format.format(Math.round(days / 30.44), 'month')
}

/**
 * "Mo., 14.06.2026" — die Datumsspalte der Fallschirme und der Unterhaltung. Ohne Datum
 * steht der Platzhalter, den der Schirm dort führt.
 */
export function dayWithWeekday(iso: string | null | undefined, fallback: string | null = '—'): string | null {
  return iso
    ? new Date(iso).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
    : fallback
}

/** "8. Sep. 2026" — das Datum eines Releases, wo der Wochentag nichts sagt. */
export function monthDate(iso: string | null | undefined): string {
  return iso
    ? new Date(iso).toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: 'numeric' })
    : ''
}

/** "14.06.2026". */
export function shortDate(date: string | Date, zone?: string | null): string {
  return new Date(date).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: zone ?? undefined })
}

/** "Sonntag, 14. Juni 2026". */
export function longDate(iso: string): string {
  return new Date(iso).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
}

/** "14.06." — mit Jahr "14.06.2026". */
export function dayMonth(iso: string, withYear = false): string {
  return new Date(iso).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', ...(withYear && { year: 'numeric' as const }) })
}

/** "Jun." — mit Jahr "Jun. 2026". */
export function monthLabel(date: Date, withYear = false): string {
  return date.toLocaleDateString('de-DE', { month: 'short', ...(withYear && { year: 'numeric' as const }) })
}

/** "19.12.2026, 09:00 MEZ" — ein Zeitpunkt auf der Uhr des Studios, nicht des Browsers. */
export function studioTime(iso: string, zone: string | null, withYear = true): string {
  return new Date(iso).toLocaleString('de-DE', {
    day: '2-digit',
    month: '2-digit',
    ...(withYear && { year: 'numeric' as const }),
    hour: '2-digit',
    minute: '2-digit',
    timeZone: zone ?? undefined,
    timeZoneName: 'short',
  })
}

/** "Heute", "Gestern", sonst "So., 20.12.2026" — beide Seiten als YYYY-MM-DD. */
export function dayHeading(day: string, today: string): string {
  const behind = Math.round((Date.parse(today) - Date.parse(day)) / 86_400_000)
  if (behind === 0) return 'Heute'
  if (behind === 1) return 'Gestern'

  return dayWithWeekday(day) as string
}

/** "14:32" auf der Uhr des Studios. */
export function clockTime(iso: string, zone?: string | null): string {
  return new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit', timeZone: zone ?? undefined })
}

/** Der heutige Tag auf der Uhr des Studios, als YYYY-MM-DD. */
export function todayIn(zone?: string | null): string {
  return new Date().toLocaleDateString('sv-SE', { timeZone: zone ?? undefined })
}

export function isPriorYear(iso: string | null | undefined, from = new Date()): boolean {
  if (!iso || !/^\d{4}-\d{2}-\d{2}$/.test(iso)) return false

  return Number(iso.slice(0, 4)) < from.getFullYear()
}
