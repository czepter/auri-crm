import { callApi } from './apiClient'

export function offlineHint(name: string | null): string {
  return `Frag ${name?.trim() ? `bei ${name}` : 'beim Studio'} nach, wenn du die Bilder brauchst.`
}

/** The studio's name and nothing else: for a live address the answer also carries the gallery title. */
export async function studioName(apiBase: string, address: string, requestId: string): Promise<string | null> {
  const response = await callApi(apiBase, `/api/gallery-home?adresse=${encodeURIComponent(address)}`, requestId, {
    headers: { Accept: 'application/json' },
  })
  if (!response.ok) return null

  const payload = await response.json().catch(() => null)
  const name: unknown = payload?.mode === 'overview' ? payload.studio?.name : null

  return typeof name === 'string' && name.trim() !== '' ? name : null
}

/** One status and header set, so a withdrawn address and an unknown one cannot be told apart. */
export function markOffline(response: ResponseInit & { headers: Headers }): void {
  response.status = 404
  response.headers.set('Cache-Control', 'no-store')
  response.headers.set('X-Robots-Tag', 'noindex, nofollow')
}
