import type { Permissions } from '@/admin/lib/galleryPermissions'

export type PresetSet = { name: string; access: 'internal' | 'guests' }

export type PresetRelease = {
  view_mode: 'none' | 'text' | 'logo' | 'locked'
  watermark_text: string | null
  download_rule: 'open' | 'after_payment' | 'off'
  download_sizes: ('original' | 'web')[]
  permissions: Permissions
  intro_enabled: boolean
}

export const DEFAULT_RELEASE: PresetRelease = {
  view_mode: 'none',
  watermark_text: null,
  download_rule: 'open',
  download_sizes: ['original', 'web'],
  permissions: {
    client: { favorites: true, comments: true, hide: true, share: true },
    guest: { favorites: true, comments: false, hide: false, share: true },
  },
  intro_enabled: false,
}

type Row = {
  viewMode: string | null
  watermarkText?: string | null
  downloadRule: string | null
  downloadSizes: string[] | null
  permissions: Record<string, Record<string, boolean>> | null
  introEnabled: boolean | null
}

/*
 * Ganz oder gar nicht, wie die Gestaltung: eine Vorlage setzt die Freigabe
 * oder lässt sie offen. Offen heißt null, und was fehlt, kommt aus den
 * Vorgaben der Galerie.
 */
export function releaseOf(row: Row): PresetRelease | null {
  if (row.viewMode === null && row.downloadRule === null && row.downloadSizes === null && row.permissions === null && row.introEnabled === null) {
    return null
  }

  return {
    ...DEFAULT_RELEASE,
    ...(row.viewMode === null ? {} : { view_mode: row.viewMode as PresetRelease['view_mode'] }),
    ...(row.watermarkText === undefined ? {} : { watermark_text: row.watermarkText }),
    ...(row.downloadRule === null ? {} : { download_rule: row.downloadRule as PresetRelease['download_rule'] }),
    ...(row.downloadSizes === null ? {} : { download_sizes: row.downloadSizes as PresetRelease['download_sizes'] }),
    ...(row.permissions === null ? {} : { permissions: row.permissions as Permissions }),
    ...(row.introEnabled === null ? {} : { intro_enabled: row.introEnabled }),
  }
}

/** Ein Name genügt; leere und doppelte (ohne Groß-/Kleinschreibung) legen nichts an. */
export function addSet(sets: PresetSet[], name: string): PresetSet[] {
  const trimmed = name.trim()

  if (trimmed === '' || sets.some((set) => set.name.toLowerCase() === trimmed.toLowerCase())) {
    return sets
  }

  return [...sets, { name: trimmed, access: 'internal' }]
}

export function withAccess(sets: PresetSet[], index: number, access: PresetSet['access']): PresetSet[] {
  return sets.map((set, at) => (at === index ? { ...set, access } : set))
}

export function withoutSet(sets: PresetSet[], index: number): PresetSet[] {
  return sets.filter((_, at) => at !== index)
}

export function formatPresetSets(sets: PresetSet[] | null | undefined): string {
  return (sets ?? []).map((set) => set.name).join(', ')
}

export function parsePresetSets(raw: string, existing: PresetSet[] | null | undefined): PresetSet[] {
  const byName = new Map((existing ?? []).map((set) => [set.name.toLowerCase(), set.access]))
  const seen = new Set<string>()
  const out: PresetSet[] = []

  for (const part of raw.split(',')) {
    const name = part.trim()
    const key = name.toLowerCase()
    if (name === '' || seen.has(key)) continue
    seen.add(key)
    out.push({ name, access: byName.get(key) ?? 'internal' })
  }

  return out
}

export function clientPermissionsEnabled(permissions: Permissions | null | undefined): boolean {
  const client = permissions?.client
  if (!client) return true

  return Boolean(client.favorites || client.comments || client.hide || client.share)
}

export function guestPermissionsEnabled(permissions: Permissions | null | undefined): boolean {
  const guest = permissions?.guest
  if (!guest) return true

  return Boolean(guest.favorites || guest.share)
}

export function withClientPermissions(permissions: Permissions, enabled: boolean): Permissions {
  return {
    ...permissions,
    client: { favorites: enabled, comments: enabled, hide: enabled, share: enabled },
  }
}

export function withGuestPermissions(permissions: Permissions, enabled: boolean): Permissions {
  return {
    ...permissions,
    guest: { favorites: enabled, comments: permissions.guest.comments && enabled, hide: false, share: enabled },
  }
}
