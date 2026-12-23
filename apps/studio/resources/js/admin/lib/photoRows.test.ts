import { describe, expect, it } from 'vitest'
import { photoRows, visibleRows } from './photoRows'

const landscape = { width: 3000, height: 2000 }
const portrait = { width: 2000, height: 3000 }
const mixed = [landscape, portrait, landscape, landscape, portrait, landscape, portrait, landscape, landscape]

describe('photoRows', () => {
  it('keeps the order and places every picture once', () => {
    const rows = photoRows(mixed, 1000, 200, 8)

    expect(rows.flatMap((row) => Array.from({ length: row.end - row.start }, (_, i) => row.start + i))).toEqual(mixed.map((_, i) => i))
  })

  it('fills the width exactly with widths and gaps and keeps each ratio', () => {
    const rows = photoRows(mixed, 1000.6, 200, 8)

    for (const row of rows.slice(0, -1)) {
      expect(row.widths.reduce((a, b) => a + b, 0) + 8 * (row.widths.length - 1)).toBe(1000)
      row.widths.forEach((width, i) => {
        const { width: w, height: h } = mixed[row.start + i]
        expect(Math.abs(width - (w / h) * row.height)).toBeLessThan(2)
      })
    }
  })

  it('stacks rows with the gap between them', () => {
    const rows = photoRows(mixed, 1000, 200, 8)

    rows.slice(1).forEach((row, i) => expect(row.top).toBe(rows[i].top + rows[i].height + 8))
  })

  it('does not stretch an incomplete last row', () => {
    expect(photoRows([landscape], 1000, 200, 8)).toEqual([{ start: 0, end: 1, height: 200, widths: [300], top: 0 }])
  })

  it('gives a panorama its own lower row', () => {
    const rows = photoRows([{ width: 8000, height: 1000 }, landscape], 800, 200, 8)

    expect(rows[0]).toMatchObject({ start: 0, end: 1, height: 100, widths: [800] })
  })

  it('treats an unknown size as 3:2', () => {
    expect(photoRows([{ width: null, height: null }], 1000, 200, 8)[0].widths).toEqual([300])
  })

  it('has no rows without a width', () => {
    expect(photoRows(mixed, 0, 200, 8)).toEqual([])
  })
})

describe('visibleRows', () => {
  const rows = [100, 300, 50, 200, 100].reduce<{ start: number; end: number; height: number; widths: number[]; top: number }[]>(
    (all, height) => [...all, { start: 0, end: 0, height, widths: [], top: all.reduce((sum, row) => sum + row.height, 0) }],
    [],
  )

  it('returns the rows crossing the window over uneven heights', () => {
    expect(visibleRows(rows, 0, 100, 0)).toEqual([0, 1])
    expect(visibleRows(rows, 390, 100, 0)).toEqual([1, 4])
    expect(visibleRows(rows, 390, 100, 200)).toEqual([1, 5])
  })

  it('is empty away from the grid', () => {
    expect(visibleRows(rows, 5000, 100, 0)).toEqual([5, 5])
    expect(visibleRows(rows, -5000, 100, 0)).toEqual([0, 0])
  })
})
