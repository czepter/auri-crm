// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Board from './Board.vue'

const routerPost = vi.fn()
const routerVisit = vi.fn()

vi.mock('@inertiajs/vue3', async () => {
  const { defineComponent, reactive } = await import('vue')
  return {
    Link: defineComponent({
      props: { href: { type: String, required: true } },
      template: '<a :href="href"><slot /></a>',
    }),
    router: {
      post: (...args: unknown[]) => routerPost(...args),
      visit: (...args: unknown[]) => routerVisit(...args),
      on: () => () => {},
    },
    usePage: () => ({
      props: {
        auth: { user: { name: 'Team Nordlicht', role: 'admin' }, can: ['manage_leads', 'manage_quotes'] },
        nav: { leads: 3 },
        brand: 'Nordlicht Fotografie',
        brandLogo: null,
        recent: [],
        flash: {},
      },
      url: '/anfragen',
    }),
    useForm: (initial: Record<string, unknown>) =>
      reactive({ ...initial, processing: false, errors: {}, post: vi.fn(), reset: vi.fn() }),
  }
})

const rows: App.Crm.Data.LeadCardData[] = [
  {
    id: 'c-charlotte',
    type: 'Hochzeit',
    typeKey: 'wedding',
    names: 'Charlotte Vehse & Paul Rieck',
    date: '2027-06-12',
    shootCount: 1,
    venue: 'Gut Basthorst',
    source: 'Empfehlung',
    stage: 'new',
    daysInStage: 10,
    stale: true,
    value: null,
    lastAt: new Date(Date.now() - 10 * 86_400_000).toISOString(),
    conflicts: [
      {
        source: 'shoot',
        projectId: 'p-existing',
        projectName: 'Hochzeit Meyer',
        venue: null,
        kind: 'Hochzeit',
        label: null,
        personId: null,
        booked: true,
      },
    ],
  },
  {
    id: 'c-jasmin',
    type: 'Hochzeit',
    typeKey: 'wedding',
    names: 'Jasmin & Kolja Petersen',
    date: '2027-08-21',
    shootCount: 1,
    venue: null,
    source: 'Website',
    stage: 'contacted',
    daysInStage: 4,
    stale: true,
    value: null,
    lastAt: new Date(Date.now() - 4 * 86_400_000).toISOString(),
    conflicts: [],
  },
  {
    id: 'c-nina',
    type: 'Porträt',
    typeKey: 'portrait',
    names: 'Nina Sturm',
    date: null,
    shootCount: 1,
    venue: null,
    source: 'Instagram',
    stage: 'new',
    daysInStage: 1,
    stale: false,
    value: null,
    lastAt: new Date(Date.now() - 86_400_000).toISOString(),
    conflicts: [],
  },
]

const baseProps = () => ({
  columns: [
    { stage: 'new', label: 'Neu', cards: [rows[0], rows[2]], total: 0 },
    { stage: 'contacted', label: 'Kontaktiert', cards: [rows[1]], total: 0 },
  ],
  groups: [
    { key: 'unbeantwortet', rows },
    { key: 'angebot', rows: [] },
    { key: 'angenommen', rows: [] },
  ],
  queue: [
    {
      key: 'unbeantwortet',
      rows: [
        { id: 'c-charlotte', name: rows[0].names, date: rows[0].date, text: null, open: false, waitingDays: 10, step: 'reply' },
        { id: 'c-jasmin', name: rows[1].names, date: rows[1].date, text: null, open: false, waitingDays: 4, step: 'reply' },
        { id: 'c-nina', name: rows[2].names, date: null, text: null, open: false, waitingDays: 1, step: 'date' },
      ],
    },
  ],
  tab: 'du_bist_dran',
  tabCounts: { du_bist_dran: 3, kunde_ist_dran: 5, gebucht: 2, alle: 10 },
  rows,
  view: 'liste',
  stageSettings: null,
  workflow: null,
  settingsSelection: null,
  returnTo: null,
})

let app: ReturnType<typeof createApp> | undefined

function mountBoard(overrides: Partial<ReturnType<typeof baseProps>> = {}) {
  const root = document.createElement('div')
  document.body.appendChild(root)
  app = createApp(Board, { ...baseProps(), ...overrides } as never)
  app.config.globalProperties.$page = { props: { brand: 'Nordlicht Fotografie', brandLogo: null } } as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  return root
}

beforeEach(() => {
  routerPost.mockReset()
  routerVisit.mockReset()
  Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() }, configurable: true })
})

afterEach(() => {
  app?.unmount()
  document.body.innerHTML = ''
})

describe('Anfragen-Liste (Board 06)', () => {
  it('renders answer-first heading, SectionTabs with counts, waiting-time order, conflict markers, and next-step links without middots', async () => {
    const root = mountBoard()
    await nextTick()

    const heading = root.querySelector('h1')!
    expect(heading.textContent?.trim()).toBe('3 Anfragen warten auf Antwort')
    expect(root.textContent).toContain('Die älteste seit 10 Tagen')

    const nav = root.querySelector('[data-slot="section-tabs"]')!
    expect(nav).not.toBeNull()
    const tabLinks = [...nav.querySelectorAll('a')]
    expect(
      tabLinks.map((a) => [...a.querySelectorAll('span')].map((s) => s.textContent?.trim()).join(' ')),
    ).toEqual([
      'Du bist dran 3',
      'Kunde ist dran 5',
      'Gebucht 2',
      'Alle 10',
    ])
    expect(tabLinks[0].getAttribute('aria-current')).toBe('page')

    const tableRows = [...root.querySelectorAll('tbody tr')]
    expect(tableRows).toHaveLength(3)
    expect(tableRows[0].textContent).toContain('Charlotte Vehse & Paul Rieck')
    expect(tableRows[0].textContent).toContain('10 Tage')
    expect(tableRows[0].textContent).toContain('Termin belegt')
    expect(tableRows[0].textContent).toContain('Antworten')

    expect(tableRows[1].textContent).toContain('Jasmin & Kolja Petersen')
    expect(tableRows[1].textContent).toContain('4 Tage')
    expect(tableRows[1].textContent).toContain('Frei')
    expect(tableRows[1].textContent).toContain('Angebot erstellen')

    expect(tableRows[2].textContent).toContain('Nina Sturm')
    expect(tableRows[2].textContent).toContain('1 Tag')
    expect(tableRows[2].textContent).toContain('Noch offen')
    expect(tableRows[2].textContent).toContain('Datum erfragen')

    // Zero middots in the list surface
    expect(root.querySelector('main')!.textContent).not.toContain('·')
  })

  it('shows booked rows linking to /auftraege/{id} and omits unshipped Formular einbinden CTA in empty state', async () => {
    const bookedRoot = mountBoard({
      tab: 'gebucht',
      rows: [{ ...rows[1], id: 'c-booked', stage: 'booked', conflicts: [] }],
    })
    await nextTick()
    const bookedLink = bookedRoot.querySelector('tbody tr a') as HTMLAnchorElement
    expect(bookedLink.getAttribute('href')).toBe('/auftraege/c-booked')

    app?.unmount()
    document.body.innerHTML = ''

    const emptyRoot = mountBoard({
      columns: [],
      groups: [],
      queue: [],
      rows: [],
      tabCounts: { du_bist_dran: 0, kunde_ist_dran: 0, gebucht: 0, alle: 0 },
    })
    await nextTick()
    expect(emptyRoot.textContent).toContain('Noch keine Anfragen')
    expect(emptyRoot.textContent).toContain('Anfrage erfassen')
    expect(emptyRoot.textContent).not.toContain('Formular einbinden')
  })

  it('T-F11: uses waitingForReplyCount for the Wartet auf Antwort heading and labels competing unbooked inquiries as Weitere Anfrage', async () => {
    const competingRow: App.Crm.Data.LeadCardData = {
      ...rows[1],
      id: 'c-competing',
      stage: 'new',
      conflicts: [
        {
          source: 'shoot',
          projectId: 'p-other-lead',
          projectName: 'Anfrage Lea & Jonas',
          venue: null,
          kind: 'Hochzeit',
          label: null,
          personId: null,
          booked: false,
        },
      ],
    }

    const root = mountBoard({
      rows: [rows[0], competingRow],
      groups: [
        { key: 'unbeantwortet', rows: [rows[0], competingRow] },
        { key: 'wartet', rows: [] },
        { key: 'angebot', rows: [] },
        { key: 'angenommen', rows: [rows[2]] },
      ],
      waitingForReplyCount: 2,
      tabCounts: { du_bist_dran: 3, kunde_ist_dran: 4, gebucht: 0, alle: 7 },
    } as never)
    await nextTick()

    expect(root.querySelector('h1')!.textContent?.trim()).toBe('2 Anfragen warten auf Antwort')
    expect(root.textContent).toContain('Weitere Anfrage')
    expect(root.textContent).not.toContain('Datum doppelt belegt')
  })
})
