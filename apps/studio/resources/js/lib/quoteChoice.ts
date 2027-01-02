/** Mirrors App\Quotes\Models\Quote::isConfigurable(). */
export function clientChooses(quote: { pricingMode: string; hourlyRate: number | null; items: { selectable: boolean }[] }): boolean {
  return quote.hourlyRate !== null || (quote.pricingMode === 'choice' && quote.items.some((i) => i.selectable))
}

/** Mirrors App\Quotes\Models\QuoteItem::isCharged(). */
export function isCharged(item: { selectable: boolean; selected: boolean }): boolean {
  return !item.selectable || item.selected
}
