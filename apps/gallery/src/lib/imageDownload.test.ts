import { describe, expect, it } from 'vitest'
import { fileNameOf } from './imageDownload'

describe('fileNameOf', () => {
  it('reads the plain and the encoded form', () => {
    expect(fileNameOf('attachment; filename=IMG_0001.jpg')).toBe('IMG_0001.jpg')
    expect(fileNameOf('attachment; filename="IMG 1.jpg"; filename*=UTF-8\'\'Gr%C3%BC%C3%9Fe.jpg')).toBe('Grüße.jpg')
  })

  it('answers null without a header', () => {
    expect(fileNameOf(null)).toBeNull()
  })
})
