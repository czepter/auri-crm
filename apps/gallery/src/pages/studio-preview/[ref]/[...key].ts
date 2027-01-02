import type { APIRoute } from 'astro'
import { callApi } from '../../../lib/apiClient'
import { studioPreviewCookieName } from '../../../lib/studioPreview'

export const GET: APIRoute = async ({ params, url, cookies, locals }) => {
  const ref = params.ref
  const key = params.key

  if (!ref || !key) {
    return new Response(null, { status: 404 })
  }

  const studioPreview = cookies.get(studioPreviewCookieName(ref))?.value ?? null

  if (!studioPreview) {
    return new Response(null, { status: 404 })
  }

  const apiBase = process.env.API_URL ?? 'http://localhost:8000'
  const encodedKey = key.split('/').map(encodeURIComponent).join('/')
  const query = url.searchParams.toString()
  const path = `/api/galleries/${encodeURIComponent(ref)}/entwurf-bilder/${encodedKey}${query ? `?${query}` : ''}`

  const upstream = await callApi(apiBase, path, locals.requestId, {
    headers: { 'X-Studio-Preview': studioPreview },
  })

  if (!upstream.ok) {
    return new Response(null, { status: upstream.status })
  }

  return new Response(upstream.body, {
    status: 200,
    headers: {
      'Content-Type': upstream.headers.get('Content-Type') ?? 'application/octet-stream',
      'Cache-Control': 'private, no-store',
    },
  })
}
