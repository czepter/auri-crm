import { passHeader } from './favorites'

/** The file name the api put on the response, or null when it sent none. */
export function fileNameOf(disposition: string | null): string | null {
  const encoded = disposition?.match(/filename\*=UTF-8''([^;]+)/i)?.[1]
  if (encoded) return decodeURIComponent(encoded)

  return disposition?.match(/filename="?([^";]+)"?/i)?.[1] ?? null
}

/** Saves one original; false when the api refused, so the caller can send the guest to the download sheet. */
export async function downloadImage(
  apiBase: string,
  galleryRef: string,
  key: string,
  pass: string | null,
  guestPass: string | null,
): Promise<boolean> {
  const response = await fetch(`${apiBase}/api/galleries/${galleryRef}/download/bild`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...passHeader(pass) },
    body: JSON.stringify({ key, guest_pass: guestPass }),
  })

  if (!response.ok) return false

  const link = document.createElement('a')
  link.href = URL.createObjectURL(await response.blob())
  link.download = fileNameOf(response.headers.get('Content-Disposition')) ?? key.split('/').pop() ?? 'bild'
  link.click()
  URL.revokeObjectURL(link.href)

  return true
}
