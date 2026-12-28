import { eurosToCents } from '@/lib/money'

/** German rates in use for invoices an earlier system issued; 16 and 5 percent ran in the second half of 2020. */
export const RATES = [1900, 700, 1600, 500, 0]

export type PaidState = 'paid' | 'partial' | 'open'

export type ImportState = {
  number: string
  issuedOn: string
  dueOn: string
  mode: 'total' | 'items'
  gross: string
  rate: number
  vat: string
  items: { title: string; description: string | null; quantity: number; unit_price: number | null; discount_type: string | null; discount_value: number | null; vat_rate: number | null }[]
  discount: { type: string | null; value: number | null }
  total: string
  paid: PaidState
  paidOn: string
  payments: { paidOn: string; amount: string }[]
}

/** Mirrors InvoiceFigures::fromGross(): half-up on the net, the VAT is the rest. */
export function vatOf(gross: number, rate: number): number {
  if (rate <= 0) return 0

  return gross - Math.floor((gross * 10_000 + Math.floor((10_000 + rate) / 2)) / (10_000 + rate))
}

export function importPayload(state: ImportState) {
  const gross = eurosToCents(state.gross)
  const vat = eurosToCents(state.vat)
  const edited = state.mode === 'total'
    && gross !== null && !Number.isNaN(gross)
    && vat !== null && !Number.isNaN(vat)
    && vat !== vatOf(gross, state.rate)

  return {
    number: state.number,
    issued_on: state.issuedOn || null,
    due_on: state.dueOn || null,
    total: state.mode === 'total' ? gross : eurosToCents(state.total),
    vat_rate: state.rate,
    ...(state.mode === 'items'
      ? { items: state.items, discount_type: state.discount.type, discount_value: state.discount.value }
      : {}),
    ...(edited ? { tax_lines: [{ rate: state.rate, net: gross - vat, vat }] } : {}),
    ...(state.paid === 'paid' ? { paid_on: state.paidOn || null } : {}),
    ...(state.paid === 'partial' ? { payments: state.payments.map((row) => ({ amount: eurosToCents(row.amount), paid_on: row.paidOn || null })) } : {}),
  }
}
