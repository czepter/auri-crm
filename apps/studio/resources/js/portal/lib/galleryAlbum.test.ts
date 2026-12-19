import { describe, expect, it } from 'vitest'
import { albumLabel, albumOver } from './galleryAlbum'

const t = (key: string, values: Record<string, unknown>) => `${key}:${JSON.stringify(values)}`

describe('albumLabel', () => {
  it('names count and limit when the gallery has one', () => {
    expect(albumLabel({ count: 53, limit: 60 }, t)).toBe('gallery.albumCounter:{"count":53,"limit":60}')
  })

  it('shows the count alone without a package value', () => {
    expect(albumLabel({ count: 53, limit: null }, t)).toBe('gallery.albumCount:{"count":53}')
  })
})

describe('albumOver', () => {
  it('counts only what is past the limit', () => {
    expect(albumOver({ count: 62, limit: 60 })).toBe(2)
    expect(albumOver({ count: 60, limit: 60 })).toBe(0)
    expect(albumOver({ count: 99, limit: null })).toBe(0)
  })
})
