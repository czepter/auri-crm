export class RedirectingError extends Error {}

export async function followRedirect(response: Response): Promise<boolean> {
  if (response.status !== 401 && response.status !== 403) return false

  try {
    const body = await response.clone().json()

    if (typeof body?.redirect === 'string' && /^\/(?!\/)[^\\\x00-\x1F\x7F]*$/.test(body.redirect)) {
      window.location.assign(body.redirect)
      return true
    }
  } catch {
    // Non-JSON error body; keep the caller's normal failure handling.
  }

  return false
}
