type Counter = { count: number; limit: number | null }
type SurchargeCounter = Counter & { extraPriceCents: number | null }
type Translate = (key: string, values: Record<string, unknown>) => string

/** AURIC-134: "Album 53 von 60", or "Album 53" on a gallery without a package value. */
export function albumLabel(album: Counter, t: Translate): string {
  return album.limit === null
    ? t('gallery.albumSize', { count: album.count })
    : t('gallery.albumCount', { count: album.count, limit: album.limit })
}

/** How many pictures past the limit; 0 within it or without one. */
export function albumExtraCount(album: Counter): number {
  return album.limit === null ? 0 : Math.max(0, album.count - album.limit)
}

/** Alias kept for existing callers. */
export function albumOver(album: Counter): number {
  return albumExtraCount(album)
}

/** Total extra-image surcharge in cents; 0 when within limit or no price configured. */
export function albumSurchargeCents(album: SurchargeCounter): number {
  if (album.extraPriceCents === null) return 0

  return albumExtraCount(album) * album.extraPriceCents
}
