/**
 * The catalog stores a price in minor units (integer cents) and never as a
 * float — see PackageItem::$unit_price. These two are the only place that
 * boundary is crossed, so a euro string never reaches the form's own state.
 */

const PLAIN_INT = /^\d+$/
const SIMPLE_DECIMAL = /^(\d+)[.,](\d{1,2})$/
const GERMAN_THOUSANDS = /^([1-9]\d{0,2}(?:\.\d{3})+)(?:,(\d{1,2}))?$/
const PERCENT = /^(\d+)(?:[.,](\d{1,2}))?$/
// Postgres signed 32-bit integer ceiling so client-accepted amounts never overflow the column into a 500.
const MAX_CENTS = 2_147_483_647

/** A form field's euro string into minor units, null for empty, or NaN for invalid. */
export function eurosToCents(value: string): number | null {
  const trimmed = value.trim()

  if (trimmed === '') {
    return null
  }

  const negative = trimmed.startsWith('-')
  const body = negative ? trimmed.slice(1) : trimmed

  let eurosPart: string
  let centsPart = ''

  if (PLAIN_INT.test(body)) {
    eurosPart = body
  } else {
    const decimal = SIMPLE_DECIMAL.exec(body)

    if (decimal) {
      eurosPart = decimal[1]!
      centsPart = decimal[2]!
    } else {
      const grouped = GERMAN_THOUSANDS.exec(body)

      if (!grouped) {
        return Number.NaN
      }

      eurosPart = grouped[1]!.replaceAll('.', '')
      centsPart = grouped[2] ?? ''
    }
  }

  const cents = Number(eurosPart) * 100 + Number(centsPart.padEnd(2, '0'))

  if (!Number.isSafeInteger(cents) || cents > MAX_CENTS) {
    return Number.NaN
  }

  return negative && cents !== 0 ? -cents : cents
}

/** Parsed cents for live display totals, never NaN. */
export function validCents(value: string): number {
  const parsed = eurosToCents(value)

  return parsed === null || Number.isNaN(parsed) ? 0 : parsed
}

export function isInvalidEuro(value: string): boolean {
  const parsed = eurosToCents(value)

  return parsed !== null && Number.isNaN(parsed)
}

/** The inverse, for pre-filling a form from a stored minor-unit price. */
export function centsToEuros(cents: number | null): string {
  return cents === null ? '' : (cents / 100).toFixed(2)
}

/** Minor units, formatted for display — e.g. 440000 -> "4.400,00 €" (Q-02's quote table). */
export function formatEuros(cents: number): string {
  return new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(cents / 100)
}

/** The same money as a headline figure — tiles, column sums, report rows: whole euros lose the cents, anything else keeps them. */
export function formatEurosRounded(cents: number): string {
  const digits = cents % 100 === 0 ? 0 : 2

  return new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR', minimumFractionDigits: digits, maximumFractionDigits: digits })
    .format(cents / 100)
}

/**
 * A discount percentage is stored server-side as basis points (0–10000, two
 * decimal places — see App\Quotes\Enums\DiscountType) so the same "never a
 * float, never rounded until the total" rule that governs money holds for
 * percentages too. These two are the only place that boundary is crossed.
 */
export function percentToBasisPoints(value: string): number | null {
  const trimmed = value.trim()

  if (trimmed === '') {
    return null
  }

  const match = PERCENT.exec(trimmed)

  if (!match) {
    return Number.NaN
  }

  const bps = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'))

  return Number.isSafeInteger(bps) ? bps : Number.NaN
}

export function basisPointsToPercent(bps: number | null): string {
  return bps === null ? '' : (bps / 100).toFixed(2).replace('.', ',')
}

/** For reading, not for a form field: `19`, `12,5`. */
export function formatPercent(bps: number): string {
  return new Intl.NumberFormat('de-DE', { maximumFractionDigits: 2 }).format(bps / 100)
}

export type DiscountField = { type: '' | 'percentage' | 'amount'; value: number | null }

/**
 * Eine Zelle statt Auswahlfeld plus Wertfeld. Das Prozentzeichen ist die
 * Angabe der Einheit, nicht Zierde — deshalb entscheidet es über den Typ.
 */
export function parseDiscount(input: string): DiscountField {
  const trimmed = input.trim()

  if (trimmed === '') {
    return { type: '', value: null }
  }

  const percent = trimmed.endsWith('%')
  const number = percent ? trimmed.slice(0, -1) : trimmed
  const parsed = percent ? percentToBasisPoints(number) : eurosToCents(number)

  if (parsed === null || Number.isNaN(parsed) || parsed < 0) {
    return { type: percent ? 'percentage' : 'amount', value: Number.NaN }
  }

  return { type: percent ? 'percentage' : 'amount', value: parsed }
}

export function formatDiscount(type: string | null, value: number | null): string {
  if (!type || value === null) {
    return ''
  }

  return type === 'percentage' ? `${basisPointsToPercent(value)} %` : centsToEuros(value)
}
