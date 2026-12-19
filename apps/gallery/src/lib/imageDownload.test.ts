import { afterEach, describe, expect, it, vi } from 'vitest'
import { downloadImage, fileNameOf } from './imageDownload'

describe('fileNameOf', () => {
  it('reads the plain and the encoded form', () => {
    expect(fileNameOf('attachment; filename=IMG_0001.jpg')).toBe('IMG_0001.jpg')
    expect(fileNameOf('attachment; filename="IMG 1.jpg"; filename*=UTF-8\'\'Gr%C3%BC%C3%9Fe.jpg')).toBe('Grüße.jpg')
  })

  it('answers null without a header', () => {
    expect(fileNameOf(null)).toBeNull()
  })
})

describe('downloadImage', () => {
  afterEach(() => vi.unstubAllGlobals())

  const answer = (status: number, body: unknown = {}) =>
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify(body), { status })))

  it('sends the pin with the key', async () => {
    answer(422, { errors: { pin: ['x'] } })
    await downloadImage('https://api', 'g', 'a.jpg', null, null, '1234')

    const sent = JSON.parse((vi.mocked(fetch).mock.calls[0][1] as RequestInit).body as string)
    expect(sent).toMatchObject({ key: 'a.jpg', pin: '1234' })
  })

  it('reports a wrong pin apart from other refusals', async () => {
    answer(422, { errors: { pin: ['x'] } })
    expect(await downloadImage('https://api', 'g', 'a.jpg', null, null, '0000')).toBe('pin')

    answer(403)
    expect(await downloadImage('https://api', 'g', 'a.jpg', null, null, null)).toBe('refused')
  })
})
