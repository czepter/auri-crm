/** Ticked in the plan without the day the money arrived. */
export const isUndatedTick = (rate: { status: string; settledVia: string | null; paidOn: string | null }) =>
  rate.status === 'paid' && !rate.settledVia && !rate.paidOn

/** Ticked in the plan with a date that can still be corrected. */
export const isDatedTick = (rate: { status: string; settledVia: string | null; paidOn: string | null; cancelledOn?: string | null }) =>
  rate.status === 'paid' && !rate.settledVia && Boolean(rate.paidOn) && !rate.cancelledOn
