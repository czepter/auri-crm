import { describe, expect, it } from 'vitest'
import { albumExtraCount, albumLabel, albumOver, albumSurchargeCents } from './galleryAlbum'

describe('galleryAlbum (821-G1)', () => {
  it('calculates extra count and surcharge cents for all 821-G1 cases', () => {
    // Fall A: 44 chosen, limit 40, 800 cents/extra -> 4 extra, 3200 cents
    expect(albumExtraCount({ count: 44, limit: 40 })).toBe(4)
    expect(albumSurchargeCents({ count: 44, limit: 40, extraPriceCents: 800 })).toBe(3200)

    // Fall B: 38 chosen, limit 40, 800 cents/extra -> 0 extra, 0 cents
    expect(albumExtraCount({ count: 38, limit: 40 })).toBe(0)
    expect(albumSurchargeCents({ count: 38, limit: 40, extraPriceCents: 800 })).toBe(0)

    // Fall C: 44 chosen, limit 40, no extra price -> 4 extra, 0 cents
    expect(albumExtraCount({ count: 44, limit: 40 })).toBe(4)
    expect(albumSurchargeCents({ count: 44, limit: 40, extraPriceCents: null })).toBe(0)

    // No limit -> 0
    expect(albumExtraCount({ count: 44, limit: null })).toBe(0)
    expect(albumSurchargeCents({ count: 44, limit: null, extraPriceCents: 800 })).toBe(0)
  })

  it('keeps albumOver and albumLabel working', () => {
    const t = (key: string, values: Record<string, unknown>) => `${key}:${JSON.stringify(values)}`
    expect(albumOver({ count: 44, limit: 40 })).toBe(4)
    expect(albumLabel({ count: 44, limit: 40 }, t)).toBe('gallery.albumCount:{"count":44,"limit":40}')
    expect(albumLabel({ count: 12, limit: null }, t)).toBe('gallery.albumSize:{"count":12}')
  })
})
