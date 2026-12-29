import { passHeader } from './favorites'

/**
 * AURIC-355: "Aufgerufen" in the studio. Sent from the browser once the page
 * has loaded, so a link preview that fetches only the HTML never counts. The
 * api folds repeats to one per visitor and day; a failure stays silent.
 */
export async function countView(
  apiBase: string,
  galleryRef: string,
  versionPublicId: string | null,
  pass: string | null,
  guestPass: string | null,
): Promise<void> {
  if (versionPublicId === null) return

  try {
    await fetch(`${apiBase}/api/galleries/${encodeURIComponent(galleryRef)}/aufruf`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', ...passHeader(pass) },
      body: JSON.stringify({ guest_pass: guestPass }),
      keepalive: true,
    })
  } catch {}
}
