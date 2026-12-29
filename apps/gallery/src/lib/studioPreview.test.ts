import { afterEach, describe, expect, it, vi } from 'vitest'
import { isStudioHandoff, redeemStudioHandoff, studioPreviewCookieName } from './studioPreview'

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('studioPreview', () => {
  it('recognizes only studio-once handoff tokens and normalizes cookie names', () => {
    expect(isStudioHandoff('studio-once.g1.1.999.nonce.sig')).toBe(true)
    expect(isStudioHandoff('preview.g1.1.999.sig')).toBe(false)
    expect(isStudioHandoff(null)).toBe(false)
    expect(studioPreviewCookieName('hochzeit~lena-tom')).toBe('studio_preview_hochzeit_lena-tom')
  })

  it('redeems a handoff via POST /studio-preview and returns null on 404', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(new Response(JSON.stringify({ pass: 'studio.g1.1.999.sig' }), { status: 200 }))
      .mockResolvedValueOnce(new Response(null, { status: 404 }))
    vi.stubGlobal('fetch', fetchMock)

    expect(await redeemStudioHandoff('http://api.test', 'g1', 'req-1', 'studio-once.g1.1.999.n.s')).toBe('studio.g1.1.999.sig')
    expect(await redeemStudioHandoff('http://api.test', 'g1', 'req-2', 'studio-once.g1.1.999.n.s')).toBeNull()
    expect(fetchMock).toHaveBeenCalledWith(
      'http://api.test/api/galleries/g1/studio-preview',
      expect.objectContaining({ method: 'POST' }),
    )
  })
})
