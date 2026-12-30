// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Uebersicht from './Uebersicht.vue'

const mockPage = {
  url: '/',
  props: {
    brand: 'Nordlicht Fotografie',
    brandLogo: null,
    studioTimezone: 'Europe/Berlin',
    flash: {},
    nav: { leads: 1, unread: 0, projects: 1 },
    release: { version: '0.28.0', unread: false },
    auth: {
      user: { id: 'u-1', name: 'Christian Zepter', textSize: 'default' },
      can: ['view_all_cases', 'manage_contracts', 'manage_leads', 'manage_contacts', 'manage_shoots', 'manage_tasks', 'manage_messages', 'manage_quotes', 'book_project'],
    },
  },
}

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../.storybook/inertia')
  return {
    ...inertia,
    usePage: () => mockPage,
  }
})

vi.mock('vue-sonner', () => ({
  toast: { error: vi.fn(), success: vi.fn() },
  Toaster: { render: () => null },
}))

afterEach(() => {
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

const sampleInvoice: App.Payments.Data.InvoiceRowData = {
  id: 'inv-14',
  number: 'RE-2026-14',
  issuedOn: '2026-12-10',
  projectId: 'p-1',
  projectName: 'Hochzeit Meier & Kowalski',
  contact: 'Meier & Kowalski',
  amount: 119_000,
  paidAmount: 0,
  openAmount: 119_000,
  overdueAmount: 119_000,
  credited: 0,
  dueOn: '2026-12-25',
  status: 'overdue',
  statusLabel: 'Überfällig',
  overdueDays: 3,
  settledOn: null,
  cancelledOn: null,
  sentOn: '2026-12-10',
  viewedOn: '2026-12-11',
  views: [],
  hasDocument: true,
  imported: false,
  fileName: null,
  openInstallments: [{ id: 'ra-14', remaining: 119_000 }],
  creditNotes: [],
  hasUndatedTick: false,
  hasPaidInstallment: false,
  firstReminderSentAt: null,
  secondReminderSentAt: null,
  lastRemindedAt: null,
  reminderPausedAt: null,
  reminderEscalatedAt: null,
  nextReminderOn: null,
  escalateOn: null,
  reminderInstallmentId: 'ra-14',
  hasPendingStripePayment: false,
  mailRecipientName: 'Meier & Kowalski',
  mailRecipientEmail: 'lena@example.test',
  mailBlocker: null,
  legacyReminded: false,
  automationInstallmentId: null,
  automationPausedAt: null,
  secondReminderDraftPending: false,
  refunded: 0,
  refundable: 0,
}

function mountPage(props: Record<string, unknown>) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(Uebersicht, props as never) })
  app.config.globalProperties.$page = mockPage as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  return { root, app }
}

describe('AURIC-813 Start in den Tag (Boards 30, 32, 33, 34, 35)', () => {
  it('renders full state with KPI strip, Dein Tag without weather/departure, exactly one highlighted todo item, and deduplicated Am Telefon klären call', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ taskId: 't-call-1', created: true, title: 'Telefonisch klären: RE-2026-14', href: '/auftraege/p-1' }),
    })
    vi.stubGlobal('fetch', fetchMock)

    const { root, app } = mountPage({
      today: '2026-12-28',
      hour: 9,
      firstName: 'Christian',
      state: 'full',
      kpis: {
        open: 249_900,
        overdue: 119_000,
        pendingQuotes: 312_000,
        receivedThisMonth: 420_000,
        receivedCount: 4,
        receivedMonth: 'Dezember',
      },
      day: {
        todayShoots: [
          {
            id: 'sh-1',
            projectId: 'p-brandt',
            time: '11:00',
            title: 'Familienshooting Brandt',
            venue: 'Paradiespark, Jena',
            mapsUrl: 'https://www.openstreetmap.org/search?query=Paradiespark%2C%20Jena',
            people: 'Lisa Brandt',
            importantNote: 'Oma kommt erst 11:30',
            paymentSummary: { status: 'paid', amount: 39_000 },
            phone: '+49 170 1234567',
            shotListHref: '/auftraege/p-brandt/shootings',
            projectHref: '/auftraege/p-brandt',
          },
        ],
        nextShoot: null,
        laterWork: [],
      },
      todoItems: [
        {
          kind: 'overdue_invoice',
          key: 'inv:inv-14',
          highlighted: true,
          title: 'Anzahlung 1.190 € von Meier & Kowalski',
          overdueDays: 3,
          amount: 119_000,
          reminderState: 'unreminded',
          detail: 'Noch nicht erinnert',
          invoice: sampleInvoice,
          canCallTask: true,
          hasCallTask: false,
          callTaskHref: null,
          href: '/rechnungen/inv-14',
        },
        {
          kind: 'inquiry',
          key: 'lead:l-1',
          highlighted: false,
          caseId: 'l-1',
          title: 'Vehse & Rieck warten seit 10 Tagen',
          waitingDays: 10,
          hasConflict: false,
          detail: 'Hochzeit am 12.06.2027, der Tag ist noch frei',
          canReply: true,
          href: '/anfragen/l-1',
        },
      ],
      sinceYesterday: [
        { key: 'fav:g-1', kind: 'favorites', title: '18 Favoriten markiert', subtitle: 'Galerie Koch & Frey', href: '/galerien/g-1', count: 18 },
      ],
      thisWeek: [
        { date: '2026-12-29', items: [{ key: 'w-1', title: 'Galerie Haas abgeben', time: null, href: '/galerien/g-2' }] },
      ],
      emptyPipeline: null,
    })
    await settle()

    expect(root.querySelector('[data-slot="kpi-strip"]')).not.toBeNull()
    expect(root.textContent).toContain('Guten Morgen, Christian')
    expect(root.textContent).toContain('11:00')
    expect(root.textContent).toContain('Familienshooting Brandt')
    expect(root.textContent).not.toContain('Losfahren')
    expect(root.textContent).not.toContain('Wetter')
    expect(root.querySelectorAll('[data-slot="todo-primary"]').length).toBe(1)
    expect(root.querySelectorAll('[data-slot="todo-row"]').length).toBe(1)

    const callBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.includes('Am Telefon klären'))!
    expect(callBtn).toBeDefined()
    callBtn.click()
    callBtn.click()
    await settle()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock).toHaveBeenCalledWith('/rechnungen/inv-14/telefon-aufgabe', expect.objectContaining({ method: 'POST' }))

    app.unmount()
  })

  it('renders ganztägig when a shoot has no time, and no_shoot state with next shoot and real image count without target', async () => {
    const { root, app } = mountPage({
      today: '2026-12-28',
      hour: 9,
      firstName: 'Christian',
      state: 'no_shoot',
      kpis: null,
      day: {
        todayShoots: [],
        nextShoot: {
          date: '2027-01-09',
          time: null,
          title: 'Taufe Familie Lorenz',
          venue: 'Jena',
          href: '/auftraege/p-lorenz/shootings',
        },
        laterWork: [
          {
            key: 'gal:g-haas',
            title: 'Galerie Haas fertigstellen',
            subtitle: '212 Bilder',
            href: '/galerien/g-haas',
            actionLabel: 'Weitermachen',
            assetCount: 212,
          },
        ],
      },
      todoItems: [],
      sinceYesterday: [],
      thisWeek: [],
      emptyPipeline: null,
    })
    await settle()

    expect(root.querySelector('[data-slot="kpi-strip"]')).toBeNull()
    expect(root.textContent).toContain('Kein Termin heute')
    expect(root.textContent).toContain('ganztägig')
    expect(root.textContent).toContain('212 Bilder')
    expect(root.textContent).not.toContain('212 von')

    app.unmount()
  })

  it('renders pipeline_empty state with last inquiry, dormant contacts and free Saturdays, omitting Formular testen and Link kopieren', async () => {
    const { root, app } = mountPage({
      today: '2026-12-28',
      hour: 9,
      firstName: 'Christian',
      state: 'pipeline_empty',
      kpis: {
        open: 0,
        overdue: 0,
        pendingQuotes: 0,
        receivedThisMonth: 420_000,
        receivedCount: 4,
        receivedMonth: 'Dezember',
      },
      day: {
        todayShoots: [],
        nextShoot: {
          date: '2027-01-09',
          time: '14:00',
          title: 'Taufe Familie Lorenz',
          venue: null,
          href: '/auftraege/p-lorenz/shootings',
        },
        laterWork: [],
      },
      todoItems: [],
      sinceYesterday: [],
      thisWeek: [],
      emptyPipeline: {
        lastInquiryAt: '2026-12-09T10:00:00+01:00',
        daysSinceLastInquiry: 19,
        dormantContacts: {
          count: 14,
          yearLabel: '2025',
          href: '/kontakte?filter=inaktiv',
        },
        freeSaturdays: [
          { date: '2027-01-16', href: '/shootings/neu?datum=2027-01-16' },
          { date: '2027-01-23', href: '/shootings/neu?datum=2027-01-23' },
        ],
      },
    })
    await settle()

    expect(root.textContent).toContain('Keine Anfrage, kein Angebot offen')
    expect(root.textContent).toContain('Letzte Anfrage vor 19 Tagen')
    expect(root.textContent).toContain('14')
    expect(root.textContent).toContain('Nächste freie Samstage')
    expect(root.textContent).not.toContain('Formular testen')
    expect(root.textContent).not.toContain('Link kopieren')
    expect(root.textContent).not.toContain('Kommt dein Anfrageformular noch an')

    app.unmount()
  })

  it('gives each task checkbox a unique aria-label naming its task and renders thisWeek timed items without middot separators', async () => {
    const taskA: App.Crm.Data.TaskRowData = {
      id: 't-1',
      projectId: 'p-1',
      projectName: 'Meier & Kowalski',
      title: 'Ablauf bestätigen',
      description: null,
      dueOn: '2026-12-28',
      isOverdue: false,
      isDone: false,
      shootId: null,
      shootLabel: null,
      audience: 'internal',
      audienceLabel: 'Intern',
      isBlocked: false,
      blockedBy: null,
      completedOn: null,
      dueAnchorLabel: null,
      assigneeId: null,
      assigneeName: null,
      contactId: null,
      contactName: null,
      threadId: null,
      galleryListUrl: null,
      galleryListAcceptUrl: null,
      sendChannel: null,
      sendTo: null,
    }
    const taskB: App.Crm.Data.TaskRowData = {
      ...taskA,
      id: 't-2',
      title: 'Crew-Briefing verschicken',
    }

    const { root, app } = mountPage({
      today: '2026-12-28',
      hour: 9,
      firstName: 'Christian',
      state: 'no_shoot',
      kpis: null,
      day: { todayShoots: [], nextShoot: null, laterWork: [] },
      todoItems: [
        {
          kind: 'task',
          key: 'task:t-1',
          highlighted: true,
          title: taskA.title,
          detail: 'Meier & Kowalski, heute fällig',
          task: taskA,
          canComplete: true,
          href: '/auftraege/p-1/aufgaben',
        },
        {
          kind: 'task',
          key: 'task:t-2',
          highlighted: false,
          title: taskB.title,
          detail: 'Meier & Kowalski, heute fällig',
          task: taskB,
          canComplete: true,
          href: '/auftraege/p-1/aufgaben',
        },
      ],
      sinceYesterday: [],
      thisWeek: [
        { date: '2026-12-29', items: [{ key: 'w-1', title: 'Hochzeitstag', time: '09:00', href: '/auftraege/p-1/shootings' }] },
      ],
      emptyPipeline: null,
    })
    await settle()

    const checkboxes = [...root.querySelectorAll('[role="checkbox"]')]
    const labels = checkboxes.map((el) => el.getAttribute('aria-label'))
    expect(labels).toHaveLength(2)
    expect(new Set(labels).size).toBe(2)
    expect(labels[0]).toContain('Ablauf bestätigen')
    expect(labels[1]).toContain('Crew-Briefing verschicken')

    const weekSection = root.querySelector('section[aria-label="Diese Woche"]')
    expect(weekSection?.textContent).toContain('09:00')
    expect(weekSection?.textContent).not.toContain('·')

    app.unmount()
  })

  it('T-F13f: shows net receivedThisMonth with credit notes subline only when creditedThisMonth > 0', async () => {
    const { root, app } = mountPage({
      today: '2026-12-28',
      hour: 9,
      firstName: 'Christian',
      state: 'no_shoot',
      kpis: {
        open: 0,
        overdue: 0,
        pendingQuotes: 0,
        receivedThisMonth: 125_000,
        creditedThisMonth: 15_000,
        receivedCount: 2,
        receivedMonth: 'Dezember',
      },
      day: { todayShoots: [], nextShoot: null, laterWork: [] },
      todoItems: [],
      sinceYesterday: [],
      thisWeek: [],
      emptyPipeline: null,
    })
    await settle()

    const kpiStrip = root.querySelector('[data-slot="kpi-strip"]')!
    expect(kpiStrip.textContent).toContain('1.250')
    expect(kpiStrip.textContent).toContain('abzgl. 150')
    expect(kpiStrip.textContent).toContain('Gutschriften')

    app.unmount()
  })
})
