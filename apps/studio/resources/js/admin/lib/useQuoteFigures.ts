import { shallowRef, watch } from 'vue'
import { useDebounceFn } from '@vueuse/core'

/** `offset` and `total` come with an invoice: a § 19 payment taken off, and the sum before it. */
export type QuoteCalculation = { quote?: App.Quotes.Data.QuoteData; figures: App.Quotes.Data.QuoteFiguresData & { offset?: number; total?: number }; grossVat?: number | null; vatSettings?: { mode: string; rate: number; note: string | null } }

export async function calculateQuote(body: unknown, url = '/angebote/berechnen'): Promise<QuoteCalculation | null> {
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''

  try {
    const response = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
      body: JSON.stringify(body),
    })

    return response.ok ? await response.json() : null
  } catch {
    return null
  }
}

/** ADR-0006: the server's amounts for an unsaved draft; the last answer stays while the next is on its way. */
export function useQuoteCalculation(payload: () => unknown, initial: QuoteCalculation | null = null, url?: string) {
  const calculation = shallowRef(initial)
  let latest = 0

  const refresh = useDebounceFn(async () => {
    const id = ++latest
    const result = await calculateQuote(payload(), url)

    if (result && id === latest) calculation.value = result
  }, 150)

  watch(() => JSON.stringify(payload()), refresh, { immediate: initial === null && typeof window !== 'undefined' })

  return calculation
}
