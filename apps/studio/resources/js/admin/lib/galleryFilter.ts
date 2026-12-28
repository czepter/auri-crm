export type GalleryFilter = 'all' | 'draft' | 'published' | 'selection' | 'expired'

export type GalleryActionGroupKey = 'studio' | 'client' | 'expiring' | 'other'

export type GalleryListRow = App.Gallery.Data.GalleryRowData

export type GalleryView = 'list' | 'grid'

export type GalleryRowNote =
  | { kind: 'draftAssets'; count: number }
  | { kind: 'albumSubmitted'; count: number }
  | { kind: 'paymentBlocked'; openAmount: number | null }
  | { kind: 'neverDownloaded' }
  | { kind: 'neverViewed' }
  | { kind: 'albumWaiting'; selected: number; limit: number | null }
  | { kind: 'expired' }
  | { kind: 'withdrawn' }
  | { kind: 'assets'; count: number }

export type GalleryRowAction =
  | { kind: 'upload'; href: string; primary: true }
  | { kind: 'selection'; href: string; primary: false }
  | { kind: 'extend'; primary: false }
  | { kind: 'open'; href: string; primary: false }

export interface GalleryGroup<T> {
  key: GalleryActionGroupKey
  rows: T[]
}

const VIEW_KEY = 'galleries.view'
const GROUP_ORDER: GalleryActionGroupKey[] = ['studio', 'client', 'expiring', 'other']

export function loadView(): GalleryView {
  try {
    return localStorage.getItem(VIEW_KEY) === 'grid' ? 'grid' : 'list'
  } catch {
    return 'list'
  }
}

export function saveView(view: GalleryView) {
  try {
    localStorage.setItem(VIEW_KEY, view)
  } catch {
    // Privates Fenster oder gesperrter Speicher: die Wahl gilt nur bis zum Neuladen.
  }
}

export function matchesFilter(row: Pick<GalleryListRow, 'status' | 'albumListStatus'>, filter: GalleryFilter): boolean {
  if (filter === 'all') return true
  if (filter === 'draft') return row.status === 'draft' || row.status === 'prerelease'
  if (filter === 'published') return row.status === 'published'
  if (filter === 'selection') return row.albumListStatus === 'submitted' || row.albumListStatus === 'waiting'
  return row.status === 'expired'
}

export function filterGalleries<T extends Pick<GalleryListRow, 'status' | 'albumListStatus' | 'projectType'>>(
  rows: T[],
  filter: GalleryFilter,
  projectType = 'all',
): T[] {
  const typed = projectType === 'all' ? rows : rows.filter((row) => row.projectType === projectType)

  return typed.filter((row) => matchesFilter(row, filter))
}

export function groupGalleries<T extends Pick<GalleryListRow, 'actionGroup'>>(rows: T[]): GalleryGroup<T>[] {
  const buckets: Record<GalleryActionGroupKey, T[]> = {
    studio: [],
    client: [],
    expiring: [],
    other: [],
  }

  for (const row of rows) {
    if (row.actionGroup === 'studio' || row.actionGroup === 'client' || row.actionGroup === 'expiring') {
      buckets[row.actionGroup].push(row)
    } else {
      buckets.other.push(row)
    }
  }

  return GROUP_ORDER.filter((key) => buckets[key].length > 0).map((key) => ({ key, rows: buckets[key] }))
}

export function galleryRowNote(row: GalleryListRow): GalleryRowNote {
  if (row.status === 'draft' || row.status === 'prerelease') {
    return { kind: 'draftAssets', count: row.assetCount }
  }

  if (row.albumListStatus === 'submitted') {
    return { kind: 'albumSubmitted', count: row.albumSelectedCount ?? 0 }
  }

  if (row.downloadBlockedByPayment) {
    return { kind: 'paymentBlocked', openAmount: row.downloadInvoiceOpenAmount }
  }

  if (row.actionGroup === 'expiring' && row.neverDownloaded) {
    return { kind: 'neverDownloaded' }
  }

  if (row.status === 'published' && row.neverViewed) {
    return { kind: 'neverViewed' }
  }

  if (row.albumListStatus === 'waiting') {
    return { kind: 'albumWaiting', selected: row.albumSelectedCount ?? 0, limit: row.albumLimit }
  }

  if (row.status === 'expired') {
    return { kind: 'expired' }
  }

  if (row.status === 'withdrawn') {
    return { kind: 'withdrawn' }
  }

  return { kind: 'assets', count: row.assetCount }
}

export function galleryRowAction(row: Pick<GalleryListRow, 'id' | 'status' | 'actionGroup' | 'albumListStatus'>): GalleryRowAction {
  if (row.status === 'draft' || row.status === 'prerelease') {
    return { kind: 'upload', href: `/galerien/${row.id}/bilder`, primary: true }
  }

  if (row.albumListStatus === 'submitted') {
    return { kind: 'selection', href: `/galerien/${row.id}/aktivitaet`, primary: false }
  }

  if (row.actionGroup === 'expiring' || row.status === 'expired') {
    return { kind: 'extend', primary: false }
  }

  return { kind: 'open', href: `/galerien/${row.id}`, primary: false }
}
