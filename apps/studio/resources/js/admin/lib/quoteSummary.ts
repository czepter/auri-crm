import { formatEuros } from '@/lib/money'

/**
 * Was den Preis macht, steht oben — nicht was zuerst getippt wurde. Die
 * Übersicht beantwortet „wofür", das Angebot beantwortet „in welcher
 * Reihenfolge".
 */
export function topLines<T extends { netTotal: number }>(items: T[], limit = 3): { shown: T[]; rest: number } {
  const shown = [...items].sort((a, b) => b.netTotal - a.netTotal).slice(0, limit)

  return { shown, rest: Math.max(0, items.length - shown.length) }
}

export function grossTotal(quote: { net: number; vatAmount: number; vatMode: string }): number {
  return quote.vatMode === 'standard' ? quote.net + quote.vatAmount : quote.net
}

/*
 * Die Summenzeilen als Liste statt als Zweig je Fall: nur so weiss die
 * letzte Zeile, dass sie die letzte ist — im Mockup trägt allein sie die
 * Linie und das Gewicht. Q-04 setzt vatMode erst beim Versenden, ein
 * Entwurf endet deshalb bei Gesamt oder Netto.
 */
export function summaryRows(quote: App.Quotes.Data.QuoteData) {
  // total und discountAmount eines Stundensatz-Angebots schreibt erst AcceptQuote.
  const open = quote.hourlyRate !== null && quote.status !== 'accepted'
  const subtotal = quote.net + quote.discountAmount
  const rows: { label: string; value: string; rate?: number }[] = quote.discountAmount && !open
    ? [
        { label: 'quotes.subtotal', value: formatEuros(subtotal) },
        { label: 'quotes.discount', value: `−${formatEuros(quote.discountAmount)}` },
        { label: quote.vatMode === 'standard' ? 'quotes.net' : 'quotes.total', value: formatEuros(quote.net) },
      ]
    : [{ label: quote.vatMode === 'standard' ? 'quotes.net' : 'quotes.total', value: formatEuros(quote.net) }]

  if (quote.vatMode === 'standard') {
    // #412: eine Zeile je Steuersatz, bei einem Satz genau die eine.
    for (const line of quote.vatLines) {
      rows.push({ label: 'quotes.vat', value: formatEuros(line.vat), rate: line.rate })
    }

    rows.push({ label: 'quotes.total', value: formatEuros(quote.net + (quote.vatAmount ?? 0)) })
  }

  return rows.map((row, index) => ({ ...row, last: index === rows.length - 1 }))
}
