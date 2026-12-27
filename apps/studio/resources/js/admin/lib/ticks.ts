/** Ticked in the plan without the day the money arrived. */
export const isUndatedTick = (rate: { status: string; settledVia: string | null; paidOn: string | null }) =>
  rate.status === 'paid' && !rate.settledVia && !rate.paidOn
