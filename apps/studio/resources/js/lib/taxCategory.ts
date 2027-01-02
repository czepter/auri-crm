export type TaxCategory = 'standard' | 'reduced' | 'zero'

// ponytail: the client totals still need a rate until they come from the server (AURIC-826, Paket 6).
export function categoryRate(category: string | null | undefined): number | null {
  return category === 'reduced' ? 700 : category === 'zero' ? 0 : null
}
