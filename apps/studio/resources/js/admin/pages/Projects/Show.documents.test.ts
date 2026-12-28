import { describe, expect, it, vi } from 'vitest'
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
        auth: { user: { name: 'Team Nordlicht' }, can: ['manage_settings'] },
        nav: {},
        brand: 'Atelier Nordlicht',
        brandLogo: null,
        recent: [],
      },
    }),
  }
})

vi.stubGlobal('window', { location: new URL('http://localhost/') })

async function render(over: object = {}) {
  const app = createSSRApp(Show, { ...(meta.args as object), ...over } as never)
  app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht', brandLogo: null } } as typeof app.config.globalProperties.$page
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

  return renderToString(app)
}

describe('Projektansicht Unterlagen und Board 05', () => {
  it('renders unified Unterlagen with view timestamps and questionnaire progress without middle dots', async () => {
    const documents: App.Crm.Data.CaseDocumentData[] = [
      {
        id: 'q-5',
        kind: 'quote',
        title: 'Angebot AN-2026-5',
        status: 'accepted',
        viewedAt: '2026-12-11T10:00:00+01:00',
        lastViewedAt: '2026-12-11T10:00:00+01:00',
        viewCount: 1,
        href: '/angebote/q-5',
        answeredCount: null,
        questionCount: null,
      },
      {
        id: 'c-1',
        kind: 'contract',
        title: 'Hochzeitsvertrag',
        status: 'signed',
        viewedAt: '2026-12-11T12:00:00+01:00',
        lastViewedAt: '2026-12-12T09:00:00+01:00',
        viewCount: 2,
        href: '/auftraege/p-1/vertrag',
        answeredCount: null,
        questionCount: null,
      },
      {
        id: 'f-1',
        kind: 'questionnaire',
        title: 'Fragebogen zum Tagesablauf',
        status: 'shared',
        viewedAt: null,
        lastViewedAt: null,
        viewCount: 0,
        href: '/auftraege/p-1/frageboegen',
        answeredCount: 4,
        questionCount: 12,
      },
    ]

    const html = await render({ documents })

    expect(html).toContain('Unterlagen')
    expect(html).toContain('Angebot AN-2026-5')
    expect(html).toContain('Geöffnet am 11.12.')
    expect(html).toContain('Hochzeitsvertrag')
    expect(html).toContain('Geöffnet am 12.12., 2×')
    expect(html).toContain('Fragebogen zum Tagesablauf')
    expect(html).toContain('4 von 12 Fragen, Noch nicht geöffnet')
    expect(html).toContain('Kontakt')
    expect(html).toContain('Zuletzt')
    expect(html).toContain('Alles')
    expect(html).toContain('Portal öffnen')
    expect(html).toContain('Als Nächstes')
  })
})
