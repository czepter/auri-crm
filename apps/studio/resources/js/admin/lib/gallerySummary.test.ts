import { describe, expect, it } from 'vitest'
import {
  arrivalSummary,
  pinValidationState,
  presetDeviationInfo,
  settingsAnchorFor,
} from './gallerySummary'

describe('gallerySummary (Boards 51 & 52, 819-D3)', () => {
  it('summarizes how a gallery arrives for couple and guests', () => {
    const open = arrivalSummary({
      viewPassword: 'herbstlicht',
      viewMode: 'none',
      downloadRule: 'open',
      downloadSizes: ['original', 'web'],
      downloadBlockedByPayment: false,
      downloadInvoiceOpenAmount: null,
      requiresVerifiedEmail: false,
      permissions: {
        client: { favorites: true, comments: true, hide: true, share: true },
        guest: { favorites: true, comments: false, hide: false, share: true },
      },
    })

    expect(open).toEqual({
      access: 'password',
      viewMode: 'none',
      downloadRule: 'open',
      downloadSizes: ['original', 'web'],
      downloadBlockedByPayment: false,
      downloadInvoiceOpenAmount: null,
      requiresVerifiedEmail: false,
      guestActions: ['favorites', 'share'],
    })

    const locked = arrivalSummary({
      viewPassword: null,
      viewMode: 'text',
      downloadRule: 'after_payment',
      downloadSizes: ['web'],
      downloadBlockedByPayment: true,
      downloadInvoiceOpenAmount: 64_000,
      requiresVerifiedEmail: true,
      permissions: {
        client: { favorites: true, comments: false, hide: false, share: false },
        guest: { favorites: false, comments: false, hide: false, share: false },
      },
    })

    expect(locked).toEqual({
      access: 'open',
      viewMode: 'text',
      downloadRule: 'after_payment',
      downloadSizes: ['web'],
      downloadBlockedByPayment: true,
      downloadInvoiceOpenAmount: 64_000,
      requiresVerifiedEmail: true,
      guestActions: [],
    })
  })

  it('formats preset deviation count and known keys (819-D3)', () => {
    expect(presetDeviationInfo(null)).toBeNull()
    expect(presetDeviationInfo({ id: 'p1', name: 'Hochzeit', deviations: [] })).toEqual({
      name: 'Hochzeit',
      count: 0,
      keys: [],
    })
    expect(presetDeviationInfo({ id: 'p1', name: 'Hochzeit', deviations: ['download_rule'] })).toEqual({
      name: 'Hochzeit',
      count: 1,
      keys: ['download_rule'],
    })
  })

  it('validates download PIN length (empty or >= 4 valid, 1-3 tooShort)', () => {
    expect(pinValidationState('')).toBe('empty')
    expect(pinValidationState('123')).toBe('tooShort')
    expect(pinValidationState('1234')).toBe('valid')
  })

  it('maps legacy darstellung section to ansehen anchor', () => {
    expect(settingsAnchorFor('darstellung')).toBe('ansehen')
    expect(settingsAnchorFor('download')).toBe('download')
    expect(settingsAnchorFor('ablauf')).toBe('ablauf')
    expect(settingsAnchorFor('unknown')).toBe('zugang')
  })
})
