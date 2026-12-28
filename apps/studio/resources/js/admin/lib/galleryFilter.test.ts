import { describe, expect, it } from 'vitest'
import {
  filterGalleries,
  galleryRowAction,
  galleryRowNote,
  groupGalleries,
  type GalleryListRow,
} from './galleryFilter'

function row(overrides: Partial<GalleryListRow> = {}): GalleryListRow {
  return {
    id: 'g-1',
    title: 'Lena & Jonas',
    projectName: 'Hochzeit',
    projectType: 'wedding',
    projectTypeLabel: 'Hochzeit',
    assetCount: 48,
    version: 1,
    expiresAt: '2027-03-31',
    cover: null,
    status: 'published',
    downloadRule: 'open',
    eventDate: '2026-09-19',
    actionGroup: 'client',
    albumListStatus: null,
    albumSelectedCount: null,
    albumLimit: null,
    downloadBlockedByPayment: false,
    downloadInvoiceOpenAmount: null,
    viewCount: 5,
    downloadCount: 2,
    neverViewed: false,
    neverDownloaded: false,
    expiringWithinDays: null,
    ...overrides,
  }
}

describe('Board 50 gallery filtering, grouping, notes and actions (819-G1, 819-D1)', () => {
  it('groups rows into Du bist dran, Beim Kunden, Läuft bald ab, and other', () => {
    const draft = row({ id: 'a', status: 'draft', actionGroup: 'studio', version: null })
    const submitted = row({ id: 'd', status: 'published', actionGroup: 'studio', albumListStatus: 'submitted', albumSelectedCount: 30 })
    const client = row({ id: 'b', status: 'published', actionGroup: 'client', viewCount: 0, neverViewed: true })
    const expiring = row({ id: 'c', status: 'published', actionGroup: 'expiring', expiringWithinDays: 4, downloadCount: 0, neverDownloaded: true })
    const expired = row({ id: 'e', status: 'expired', actionGroup: null })

    const groups = groupGalleries([draft, client, expiring, submitted, expired])

    expect(groups.map((g) => [g.key, g.rows.map((r) => r.id)])).toEqual([
      ['studio', ['a', 'd']],
      ['client', ['b']],
      ['expiring', ['c']],
      ['other', ['e']],
    ])
  })

  it('omits empty groups', () => {
    const groups = groupGalleries([row({ id: 'b', actionGroup: 'client' })])
    expect(groups.map((g) => g.key)).toEqual(['client'])
  })

  it('filters by all, draft, published, selection, expired and projectType', () => {
    const rows = [
      row({ id: 'draft', status: 'draft', actionGroup: 'studio', projectType: 'portrait' }),
      row({ id: 'pre', status: 'prerelease', actionGroup: 'studio', projectType: 'wedding' }),
      row({ id: 'live', status: 'published', actionGroup: 'client', projectType: 'wedding' }),
      row({ id: 'sel', status: 'published', actionGroup: 'studio', albumListStatus: 'submitted', projectType: 'wedding' }),
      row({ id: 'wait', status: 'published', actionGroup: 'client', albumListStatus: 'waiting', projectType: 'portrait' }),
      row({ id: 'exp', status: 'expired', actionGroup: null, projectType: 'wedding' }),
    ]

    expect(filterGalleries(rows, 'all').map((r) => r.id)).toEqual(['draft', 'pre', 'live', 'sel', 'wait', 'exp'])
    expect(filterGalleries(rows, 'draft').map((r) => r.id)).toEqual(['draft', 'pre'])
    expect(filterGalleries(rows, 'published').map((r) => r.id)).toEqual(['live', 'sel', 'wait'])
    expect(filterGalleries(rows, 'selection').map((r) => r.id)).toEqual(['sel', 'wait'])
    expect(filterGalleries(rows, 'expired').map((r) => r.id)).toEqual(['exp'])
    expect(filterGalleries(rows, 'selection', 'portrait').map((r) => r.id)).toEqual(['wait'])
  })

  it('derives the right status note and action for each state', () => {
    const draft = row({ id: 'g-draft', status: 'draft', actionGroup: 'studio', assetCount: 212 })
    expect(galleryRowNote(draft)).toEqual({ kind: 'draftAssets', count: 212 })
    expect(galleryRowAction(draft)).toEqual({ kind: 'upload', href: '/galerien/g-draft/bilder', primary: true })

    const submitted = row({ id: 'g-sub', status: 'published', actionGroup: 'studio', albumListStatus: 'submitted', albumSelectedCount: 30 })
    expect(galleryRowNote(submitted)).toEqual({ kind: 'albumSubmitted', count: 30 })
    expect(galleryRowAction(submitted)).toEqual({ kind: 'selection', href: '/galerien/g-sub/aktivitaet', primary: false })

    const blocked = row({
      id: 'g-pay',
      status: 'published',
      actionGroup: 'client',
      downloadRule: 'after_payment',
      downloadBlockedByPayment: true,
      downloadInvoiceOpenAmount: 129_500,
    })
    expect(galleryRowNote(blocked)).toEqual({ kind: 'paymentBlocked', openAmount: 129_500 })
    expect(galleryRowAction(blocked)).toEqual({ kind: 'open', href: '/galerien/g-pay', primary: false })

    const unseen = row({ id: 'g-unseen', status: 'published', actionGroup: 'client', viewCount: 0, neverViewed: true })
    expect(galleryRowNote(unseen)).toEqual({ kind: 'neverViewed' })

    const expiring = row({ id: 'g-exp', status: 'published', actionGroup: 'expiring', expiringWithinDays: 4, downloadCount: 0, neverDownloaded: true })
    expect(galleryRowNote(expiring)).toEqual({ kind: 'neverDownloaded' })
    expect(galleryRowAction(expiring)).toEqual({ kind: 'extend', primary: false })

    const expired = row({ id: 'g-gone', status: 'expired', actionGroup: null })
    expect(galleryRowNote(expired)).toEqual({ kind: 'expired' })
    expect(galleryRowAction(expired)).toEqual({ kind: 'extend', primary: false })
  })
})
