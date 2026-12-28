import { describe, expect, it } from 'vitest'
import { shareNotice, stateKey } from './galleryPublish'

describe('galleryPublish', () => {
  it('marks published expired galleries as expired rather than online', () => {
    const expired = { deviates: false, withdrawn: false, expired: true, published: 1, assets: 12 }

    expect(stateKey(expired)).toBe('expired')
    expect(shareNotice(expired)).toBe('expired')
  })

  it('prefers withdrawn over expired', () => {
    const both = { deviates: false, withdrawn: true, expired: true, published: 1, assets: 12 }

    expect(stateKey(both)).toBe('withdrawn')
    expect(shareNotice(both)).toBe('withdrawn')
  })

  it('keeps non-expired published galleries online', () => {
    const online = { deviates: false, withdrawn: false, expired: false, published: 1, assets: 12 }

    expect(stateKey(online)).toBe('online')
    expect(shareNotice(online)).toBeNull()
  })
})
