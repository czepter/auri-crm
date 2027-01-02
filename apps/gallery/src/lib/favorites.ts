/**
 * G-09: the lightbox's two favorite calls.
 *
 * Die Kennung kommt nicht mehr von hier. Ein Herz braucht seit der
 * Gast-Identität einen Absender — den signierten Pass aus guest.ts, den der
 * Server nach einer bestätigten Adresse ausgestellt hat. Ohne ihn antwortet
 * die api 403, und das ist der Punkt: eine Markierung ohne Absender wäre auf
 * dem nächsten Gerät verloren.
 *
 * Die zufällige UUID unten lebt weiter, aber nur noch für eine Sache: was
 * jemand vor dem Anmelden markiert hat, wandert beim Bestätigen auf seine
 * Kennung (ConfirmGalleryGuest::adopt).
 *
 * G-05 (#242): the view claim is a different matter and does travel — as a
 * signed pass the api surface issued for this gallery, minted server-side
 * and handed to this module by the page. Every call carries it, because the
 * api gates all four gallery routes on it.
 */

const STORAGE_KEY = 'gallery_guest_id'

export interface GuestIdStore {
  getItem(key: string): string | null
  setItem(key: string, value: string): void
}

/** The durable id this browser favorites under — minted once, reused after. */
export function guestId(store: GuestIdStore = localStorage): string {
  const existing = store.getItem(STORAGE_KEY)
  if (existing) return existing

  const minted = crypto.randomUUID()
  store.setItem(STORAGE_KEY, minted)

  return minted
}

/** G-05 (#242): the view claim, as a bearer. Absent for a gallery with no gate. */
export function passHeader(pass?: string | null): Record<string, string> {
  return pass ? { Authorization: `Bearer ${pass}` } : {}
}

function favoritesPath(versionPublicId: string, key?: string): string {
  const base = `/api/gallery-versions/${versionPublicId}/favorites`

  return key ? `${base}/${key.split('/').map(encodeURIComponent).join('/')}` : base
}

/** Every key this guest has already favorited within one gallery version. */
export async function fetchFavorites(
  apiBase: string,
  versionPublicId: string,
  pass?: string | null,
  guestPass?: string | null,
  requiresVerifiedEmail = true,
): Promise<Set<string>> {
  const query = guestPass
    ? `guest_pass=${encodeURIComponent(guestPass)}`
    : !requiresVerifiedEmail
      ? `guest_id=${encodeURIComponent(guestId())}`
      : null

  if (!query) return new Set()

  try {
    const response = await fetch(
      `${apiBase}${favoritesPath(versionPublicId)}?${query}`,
      { headers: passHeader(pass) },
    )
    if (!response.ok) return new Set()

    const body: { favorited: string[] } = await response.json()

    return new Set(body.favorited)
  } catch {
    return new Set()
  }
}

export type FavoriteResult = boolean | 'signin' | 'throttled' | 'failed'

/**
 * Sets one asset's mark to `on`; resolves to the state the api now holds.
 * 'signin' when the guest pass is missing, expired or refused, 'throttled' on
 * 429, 'failed' for anything else — in all error cases nothing changed.
 */
export async function markFavorite(
  apiBase: string,
  versionPublicId: string,
  key: string,
  on: boolean,
  pass?: string | null,
  guestPass?: string | null,
  requiresVerifiedEmail = true,
): Promise<FavoriteResult> {
  const payload = guestPass
    ? { guest_pass: guestPass, favorited: on }
    : !requiresVerifiedEmail
      ? { guest_id: guestId(), favorited: on }
      : null

  if (!payload) return 'signin'

  try {
    const response = await fetch(`${apiBase}${favoritesPath(versionPublicId, key)}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...passHeader(pass) },
      body: JSON.stringify(payload),
    })
    if (response.status === 401 || response.status === 403) return 'signin'
    if (response.status === 429) return 'throttled'
    if (!response.ok) return 'failed'

    const body: { favorited: boolean } = await response.json()

    return body.favorited
  } catch {
    return 'failed'
  }
}

export type HeldFavoriteStore = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>

function heldKey(galleryRef: string): string {
  return `gallery_held_favorite_${galleryRef}`
}

/**
 * AURIC-111: the tap that opened the sign-in. localStorage, because signing
 * in reloads the page and may finish in another tab through the mail link.
 */
export function holdFavorite(store: HeldFavoriteStore, galleryRef: string, key: string): void {
  store.setItem(heldKey(galleryRef), key)
}

export function dropHeldFavorite(store: HeldFavoriteStore, galleryRef: string): void {
  store.removeItem(heldKey(galleryRef))
}

/**
 * What a page load does with a held tap. Signed in: hand it out, once.
 * Sheet still open: keep it, the sign-in is under way. Neither: the guest
 * walked away from the sign-in, so it goes.
 */
export function heldFavoriteOnLoad(store: HeldFavoriteStore, galleryRef: string, signedIn: boolean, midSignIn: boolean): string | null {
  if (midSignIn) return null

  const key = signedIn ? store.getItem(heldKey(galleryRef)) : null
  store.removeItem(heldKey(galleryRef))

  return key
}
