import '@inertiajs/core'

declare module '@inertiajs/core' {
  export interface InertiaConfig {
    flashDataType: { status: string | null; secret: string | null; captured?: string }
    sharedPageProps: {
      auth: { user: App.Data.StaffProfileData | null; can: App.Enums.Capability[] }
      nav: { leads: number; projects: number; unread: number; drafts: number | null } | null
      release?: { installed: string; updateAvailable: boolean } | null
      live: string | null
      flash: { status: string | null; secret: string | null }
      portalPreview: boolean
      soloStudio: boolean
      settingsLinks: { stages: boolean; templates: boolean } | null
      studioDeletion: string | null
      brand: string
      studioTimezone: string | null
      letterEditor: {
        palette: { type: string; group: string; label: string; inline: boolean }[]
        mergeFields: { path: string; sample: string }[]
      } | null
      recent: { kind: string; title: string; href: string; at: string }[] | null
      help: { slug: string; titel: string; art: string }[] | null
      portalBranding?: {
        displayName: string
        logoUrl: string | null
        accentColor: string | null
        address: string | null
      }
      portalLegal?: {
        impressumUrl: string
        datenschutzUrl: string | null
        agbUrl: string | null
        widerrufUrl: string | null
      }
      portalQuoteLegal?: {
        agb?: string
        widerruf?: string
      }
      portalNav?: {
        messaging: boolean
        unread: number
        oneBooking: boolean
        booked: boolean
      } | null
      clientRegister?: 'informal' | 'formal' | string
    }
  }
}

export {}
