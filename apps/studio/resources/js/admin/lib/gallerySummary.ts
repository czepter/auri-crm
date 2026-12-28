import type { Action, Permissions } from './galleryPermissions'

export type SettingsAnchor = 'zugang' | 'ansehen' | 'download' | 'erlaubt' | 'ablauf'

export const SETTINGS_ANCHORS: SettingsAnchor[] = ['zugang', 'ansehen', 'download', 'erlaubt', 'ablauf']

export type PresetDeviationField =
  | 'view_mode'
  | 'download_rule'
  | 'download_sizes'
  | 'permissions'
  | 'intro_enabled'
  | 'expiry_reminder'
  | 'design'
  | 'expiry'

export interface GalleryPresetStatus {
  id: string
  name: string
  deviations: string[]
}

export interface ArrivalInput {
  viewPassword: string | null
  viewMode: 'none' | 'text' | 'logo' | 'locked'
  downloadRule: 'open' | 'after_payment' | 'off'
  downloadSizes: ('original' | 'web')[]
  downloadBlockedByPayment: boolean
  downloadInvoiceOpenAmount: number | null
  requiresVerifiedEmail: boolean
  permissions: Permissions
}

export interface ArrivalSummary {
  access: 'password' | 'open'
  viewMode: 'none' | 'text' | 'logo' | 'locked'
  downloadRule: 'open' | 'after_payment' | 'off'
  downloadSizes: ('original' | 'web')[]
  downloadBlockedByPayment: boolean
  downloadInvoiceOpenAmount: number | null
  requiresVerifiedEmail: boolean
  guestActions: ('favorites' | 'comments' | 'share')[]
}

const GUEST_ACTIONS: ('favorites' | 'comments' | 'share')[] = ['favorites', 'comments', 'share']

export function arrivalSummary(input: ArrivalInput): ArrivalSummary {
  return {
    access: input.viewPassword ? 'password' : 'open',
    viewMode: input.viewMode,
    downloadRule: input.downloadRule,
    downloadSizes: input.downloadSizes,
    downloadBlockedByPayment: input.downloadBlockedByPayment,
    downloadInvoiceOpenAmount: input.downloadInvoiceOpenAmount,
    requiresVerifiedEmail: input.requiresVerifiedEmail,
    guestActions: GUEST_ACTIONS.filter((action: Action) => input.permissions.guest[action]),
  }
}

export function presetDeviationInfo(preset: GalleryPresetStatus | null): {
  name: string
  count: number
  keys: PresetDeviationField[]
} | null {
  if (!preset) return null

  const known = new Set<string>([
    'view_mode',
    'download_rule',
    'download_sizes',
    'permissions',
    'intro_enabled',
    'expiry_reminder',
    'design',
    'expiry',
  ])
  const keys = preset.deviations.filter((key): key is PresetDeviationField => known.has(key))

  return {
    name: preset.name,
    count: preset.deviations.length,
    keys,
  }
}

export function pinValidationState(pin: string): 'empty' | 'tooShort' | 'valid' {
  const trimmed = pin.trim()
  if (trimmed === '') return 'empty'
  return trimmed.length < 4 ? 'tooShort' : 'valid'
}

export function settingsAnchorFor(section: string): SettingsAnchor {
  if (section === 'darstellung') return 'ansehen'
  if (SETTINGS_ANCHORS.includes(section as SettingsAnchor)) return section as SettingsAnchor
  return 'zugang'
}
