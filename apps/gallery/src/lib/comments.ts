import { guestId, passHeader } from './favorites'

/**
 * G-12: the lightbox's comment rail — mockup 10's `.cmts`/`.lbwrite`, cut
 * from G-09 to this story.
 */
export interface GalleryComment {
  body: string
  author: string
  own: boolean
  studio: boolean
  createdAt: string
}

export type PostCommentResult =
  | { ok: true; comment: GalleryComment }
  | { ok: false; status: number; reason: 'signin' | 'validation' | 'throttled' | 'failed' }

function commentsPath(versionPublicId: string): string {
  return `/api/gallery-versions/${versionPublicId}/comments`
}

/** Every comment left on one asset, oldest first. */
export async function fetchComments(
  apiBase: string,
  versionPublicId: string,
  key: string,
  pass?: string | null,
  guestPass?: string | null,
  requiresVerifiedEmail = true,
): Promise<GalleryComment[]> {
  try {
    const params = new URLSearchParams({ asset_key: key })
    if (guestPass) params.set('guest_pass', guestPass)
    else if (!requiresVerifiedEmail) params.set('guest_id', guestId())

    const response = await fetch(
      `${apiBase}${commentsPath(versionPublicId)}?${params.toString()}`,
      { headers: passHeader(pass) },
    )
    if (!response.ok) return []

    const body: { comments: { body: string; author?: string; own?: boolean; studio?: boolean; created_at: string }[] } =
      await response.json()

    return body.comments.map((comment) => ({
      body: comment.body,
      author: comment.author ?? 'Gast',
      own: comment.own ?? false,
      studio: Boolean(comment.studio),
      createdAt: comment.created_at,
    }))
  } catch {
    return []
  }
}

/** Posts one comment as this guest; returns the stored comment or a structured failure reason. */
export async function postComment(
  apiBase: string,
  versionPublicId: string,
  key: string,
  body: string,
  pass?: string | null,
  guestPass?: string | null,
  options?: { name?: string | null; requiresVerifiedEmail?: boolean },
): Promise<PostCommentResult> {
  const requiresVerifiedEmail = options?.requiresVerifiedEmail ?? true
  const name = options?.name?.trim() ?? ''

  const payload = guestPass
    ? { guest_pass: guestPass, asset_key: key, body, ...(name !== '' ? { name } : {}) }
    : !requiresVerifiedEmail
      ? { guest_id: guestId(), asset_key: key, body, name }
      : null

  if (!payload) return { ok: false, status: 403, reason: 'signin' }

  try {
    const response = await fetch(`${apiBase}${commentsPath(versionPublicId)}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...passHeader(pass) },
      body: JSON.stringify(payload),
    })

    if (!response.ok) {
      const reason = response.status === 401 || response.status === 403
        ? 'signin'
        : response.status === 422
          ? 'validation'
          : response.status === 429
            ? 'throttled'
            : 'failed'

      return { ok: false, status: response.status, reason }
    }

    const json: { comment: { body: string; author?: string; own?: boolean; studio?: boolean; created_at: string } } =
      await response.json()

    return {
      ok: true,
      comment: {
        body: json.comment.body,
        author: json.comment.author ?? 'Gast',
        own: json.comment.own ?? false,
        studio: Boolean(json.comment.studio),
        createdAt: json.comment.created_at,
      },
    }
  } catch {
    return { ok: false, status: 0, reason: 'failed' }
  }
}
