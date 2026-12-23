export interface PhotoSize {
  width: number | null
  height: number | null
}

export interface PhotoRow {
  start: number
  end: number
  height: number
  widths: number[]
  top: number
}

const ratioOf = ({ width, height }: PhotoSize) => (width && height ? width / height : 3 / 2)

export function photoRows(photos: PhotoSize[], containerWidth: number, targetHeight: number, gap: number): PhotoRow[] {
  const full = Math.floor(containerWidth)
  if (full <= 0) return []

  const ratios = photos.map(ratioOf)
  const rows: PhotoRow[] = []
  let start = 0
  let top = 0

  while (start < ratios.length) {
    const heightFor = (end: number, sum: number) => (full - gap * (end - start - 1)) / sum
    let end = start + 1
    let sum = ratios[start]

    while (end < ratios.length && heightFor(end, sum) > targetHeight) {
      const next = heightFor(end + 1, sum + ratios[end])
      if (next < targetHeight && targetHeight - next > heightFor(end, sum) - targetHeight) break
      sum += ratios[end]
      end++
    }

    const fill = heightFor(end, sum)
    // Only the very last row may stay short of the container edge.
    const open = end === ratios.length && fill > targetHeight
    const exact = open ? targetHeight : fill
    const content = open ? Math.floor(sum * targetHeight) : full - gap * (end - start - 1)

    // Rounding the running edge, not each width, keeps the sum exact.
    let ratioSoFar = 0
    let edge = 0
    const widths = ratios.slice(start, end).map((ratio) => {
      ratioSoFar += ratio
      const next = Math.round((ratioSoFar / sum) * content)
      const width = next - edge
      edge = next

      return width
    })

    const height = Math.round(exact)
    rows.push({ start, end, height, widths, top })
    top += height + gap
    start = end
  }

  return rows
}

export function visibleRows(rows: PhotoRow[], viewTop: number, viewHeight: number, overscanPx: number): [number, number] {
  const firstWhere = (test: (row: PhotoRow) => boolean) => {
    let low = 0
    let high = rows.length

    while (low < high) {
      const middle = (low + high) >> 1
      if (test(rows[middle])) high = middle
      else low = middle + 1
    }

    return low
  }

  const from = viewTop - overscanPx
  const to = viewTop + viewHeight + overscanPx
  const first = firstWhere((row) => row.top + row.height > from)

  return [first, Math.max(first, firstWhere((row) => row.top >= to))]
}
