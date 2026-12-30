import { passHeader } from './favorites'

/** The file name the api put on the response, or null when it sent none. */
export function fileNameOf(disposition: string | null): string | null {
  const encoded = disposition?.match(/filename\*=UTF-8''([^;]+)/i)?.[1]
  if (encoded) return decodeURIComponent(encoded)

  return disposition?.match(/filename="?([^";]+)"?/i)?.[1] ?? null
}

export type ImageDownloadResult = 'saved' | 'pin' | 'refused'

/** Saves one original; 'refused' sends the guest to the download sheet, 'pin' asks for the code again. */
export async function downloadImage(
  apiBase: string,
  galleryRef: string,
  key: string,
  pass: string | null,
  guestPass: string | null,
  pin: string | null,
): Promise<ImageDownloadResult> {
  const response = await fetch(`${apiBase}/api/galleries/${encodeURIComponent(galleryRef)}/download/bild`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...passHeader(pass) },
    body: JSON.stringify({ key, guest_pass: guestPass, pin }),
  })

  if (response.status === 422) {
    const body: { errors?: Record<string, string[]> } = await response.json().catch(() => ({}))

    return body.errors && 'pin' in body.errors ? 'pin' : 'refused'
  }

  if (!response.ok) return 'refused'

  const link = document.createElement('a')
  link.href = URL.createObjectURL(await response.blob())
  link.download = fileNameOf(response.headers.get('Content-Disposition')) ?? key.split('/').pop() ?? 'bild'
  link.click()
  URL.revokeObjectURL(link.href)

  return 'saved'
}
