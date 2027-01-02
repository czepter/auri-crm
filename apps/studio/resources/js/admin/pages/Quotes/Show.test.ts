// @vitest-environment happy-dom
import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

vi.mock('@inertiajs/vue3', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@inertiajs/vue3')>()

  return {
    ...actual,
    usePage: () => ({
      props: {
        auth: { user: { name: 'Team Nordlicht' }, can: ['manage_quotes'] },
        nav: {},
        brand: 'Atelier Nordlicht',
        brandLogo: null,
        recent: [],
        studioTimezone: 'Europe/Berlin',
      },
    }),
  }
})

async function render(over: object = {}) {
  const app = createSSRApp(Show, { ...(meta.args as object), ...over } as never)
  app.config.globalProperties.$page = {
    props: { brand: 'Atelier Nordlicht', brandLogo: null, studioTimezone: 'Europe/Berlin' },
  } as typeof app.config.globalProperties.$page
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

  return renderToString(app)
}

describe('Angebotsansicht (Board 08)', () => {
  beforeAll(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T12:00:00+01:00') })
  })
  afterAll(() => {
    vi.useRealTimers()
  })

  it('renders Board 08 banner, client preview, portal link, timeline, and extend action for an open sent quote', async () => {
    const sent = {
      ...meta.args!.quotes![0],
      number: 'AN-2026-4',
      status: 'sent',
      validUntil: '2027-01-01',
      net: 64000,
      vatMode: 'exempt',
      vatAmount: 0,
      portalUrl: 'https://portal.example.test/angebot/tok',
    }
    const html = await render({
      quotes: [sent],
      recipientName: 'Familie Osterhoff',
      views: [{ id: 'v-1', viewedAt: '2026-12-22T11:00:00+01:00', via: 'link', device: 'iPhone', network: null, counts: true }],
      plannedReminder: { at: '2026-12-30T09:00:00+01:00', mode: 'auto' },
      timeline: [
        { kind: 'followUp', on: null, detail: null, amount: null, count: null, href: `/angebote/${sent.id}/nachfassen`, next: true, id: null },
        { kind: 'reminderPlanned', on: '2026-12-30T09:00:00+01:00', detail: null, amount: null, count: null, href: null, next: true, id: null },
        { kind: 'expires', on: '2027-01-01', detail: null, amount: null, count: null, href: null, next: true, id: null },
        { kind: 'viewed', on: '2026-12-22T11:00:00+01:00', detail: null, amount: null, count: 1, href: null, next: false, id: 'views' },
        { kind: 'sent', on: '2026-12-21T10:00:00+01:00', detail: 'per E-Mail', amount: null, count: null, href: null, next: false, id: null },
        { kind: 'created', on: '2026-12-21T09:00:00+01:00', detail: null, amount: null, count: null, href: null, next: false, id: null },
      ],
    })

    expect(html).toContain('Angebot AN-2026-4 für Familie Osterhoff')
    expect(html).toContain('Geöffnet am 22.12., noch keine Antwort')
    expect(html).toContain('Erinnerung geht am 30.12. automatisch raus.')
    expect(html).toContain('Verlängern')
    expect(html).toContain('Jetzt nachfassen')
    expect(html).toContain('So sieht es der Kunde')
    expect(html).toContain('Im Portal ansehen')
    expect(html).toContain('Download')
    expect(html).toContain('Als Paket sichern')
    expect(html).toContain('Erinnerung')
    expect(html).toContain('30.12., geplant')
    expect(html).toContain('Läuft ab')
    expect(html).toContain('01.01.2027')
    // Chronological order: Erstellt appears before Läuft ab.
    expect(html.indexOf('Erstellt')).toBeLessThan(html.indexOf('Läuft ab'))
  })

  it('hides Verlängern and Jetzt nachfassen without permission or when expired', async () => {
    const expired = { ...meta.args!.quotes![0], status: 'expired', validUntil: '2026-12-01' }
    const htmlExpired = await render({ quotes: [expired], canManageQuotes: true })
    expect(htmlExpired).not.toContain('>Verlängern<')
    expect(htmlExpired).toContain('Angebot duplizieren')

    const sent = { ...meta.args!.quotes![0], status: 'sent', validUntil: '2027-01-01' }
    const htmlNoPerm = await render({ quotes: [sent], canManageQuotes: false })
    expect(htmlNoPerm).not.toContain('>Verlängern<')
    expect(htmlNoPerm).not.toContain('>Jetzt nachfassen<')
  })
})
