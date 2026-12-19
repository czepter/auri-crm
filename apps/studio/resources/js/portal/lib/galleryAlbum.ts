type Counter = { count: number; limit: number | null }
type Translate = (key: string, values: Record<string, unknown>) => string

/** AURIC-134: "Album 53 von 60", or "Album 53" on a gallery without a package value. */
export function albumLabel(album: Counter, t: Translate): string {
  return album.limit === null
    ? t('gallery.albumCount', { count: album.count })
    : t('gallery.albumCounter', { count: album.count, limit: album.limit })
}

/** How many pictures past the limit; 0 within it or without one. Sending stays open either way. */
export function albumOver(album: Counter): number {
  return album.limit === null ? 0 : Math.max(0, album.count - album.limit)
}
