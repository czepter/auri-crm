import { callApi } from './apiClient'

const COOKIE_PREFIX = 'studio_preview_'

export const STUDIO_PREVIEW_MAX_AGE_SECONDS = 30 * 60

export function studioPreviewCookieName(ref: string): string {
  return COOKIE_PREFIX + ref.replace(/[^a-zA-Z0-9_-]/g, '_')
}

/** `ref` arrives URL-encoded. */
export function studioPreviewImageBase(ref: string): string {
  return `/studio-preview/${ref}`
}

export function isStudioHandoff(token: string | null): token is string {
  return token !== null && token.startsWith('studio-once.')
}

export async function redeemStudioHandoff(
  apiBase: string,
  ref: string,
  requestId: string,
  token: string,
): Promise<string | null> {
  const response = await callApi(apiBase, `/api/galleries/${encodeURIComponent(ref)}/studio-preview`, requestId, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ token }),
  })

  if (!response.ok) {
    return null
  }

  return ((await response.json()) as { pass: string }).pass
}
