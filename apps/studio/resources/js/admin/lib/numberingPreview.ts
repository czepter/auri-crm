const ORDER: Record<string, number> = {
  quote: 0,
  invoice: 1,
  credit_note: 2,
}

export function orderNumberRanges(ranges: App.Settings.Data.NumberRangeData[]): App.Settings.Data.NumberRangeData[] {
  return [...ranges].sort((a, b) => (ORDER[a.documentType] ?? 99) - (ORDER[b.documentType] ?? 99))
}

export function lockedRanges(ranges: App.Settings.Data.NumberRangeData[]): App.Settings.Data.NumberRangeData[] {
  return ranges.filter((range) => !range.canSetStartingCounter)
}

export function formatGermanList(items: string[]): string {
  if (items.length <= 1) return items[0] ?? ''
  if (items.length === 2) return `${items[0]} und ${items[1]}`
  return `${items.slice(0, -1).join(', ')} und ${items[items.length - 1]}`
}

export function liveNumberPreview(
  range: App.Settings.Data.NumberRangeData,
  draft: { prefix: string; reset_rule: string; starting_counter: number },
  year: number,
): string {
  if (
    draft.prefix === range.prefix
    && draft.reset_rule === range.resetRule
    && draft.starting_counter === range.startingCounter
  ) {
    return range.nextNumberPreview
  }

  const trailingMatch = /(\d+)$/.exec(range.nextNumberPreview)
  const padWidth = trailingMatch ? trailingMatch[1].length : 4
  const currentSeq = trailingMatch ? Number(trailingMatch[1]) : range.startingCounter
  const nextSeq = range.canSetStartingCounter
    ? Math.max(1, Number.isFinite(draft.starting_counter) ? Math.floor(draft.starting_counter) : 1)
    : currentSeq
  const seqStr = String(nextSeq).padStart(padWidth, '0')
  const cleanPrefix = draft.prefix.trim().replace(/-+$/, '')

  if (draft.reset_rule === 'yearly') {
    return cleanPrefix ? `${cleanPrefix}-${year}-${seqStr}` : `${year}-${seqStr}`
  }

  return cleanPrefix ? `${cleanPrefix}-${seqStr}` : seqStr
}
