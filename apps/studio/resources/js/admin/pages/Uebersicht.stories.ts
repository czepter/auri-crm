import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Uebersicht from './Uebersicht.vue'

const sampleInvoice: App.Payments.Data.InvoiceRowData = {
  id: 'inv-14',
  number: 'RE-2026-14',
  issuedOn: '2026-12-10',
  projectId: 'p-meier',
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

const meta = {
  title: 'Bildschirme/Übersicht',
  component: Uebersicht,
  parameters: { layout: 'fullscreen', url: '/' },
  args: {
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
        key: 'lead:l-vehse',
        highlighted: false,
        caseId: 'l-vehse',
        title: 'Vehse & Rieck warten seit 10 Tagen',
        waitingDays: 10,
        hasConflict: false,
        detail: 'Hochzeit am 12.06.2027, der Tag ist noch frei',
        canReply: true,
        href: '/anfragen/l-vehse',
      },
      {
        kind: 'expiring_quote',
        key: 'quote:q-reuter',
        highlighted: false,
        quoteId: 'q-reuter',
        title: 'Angebot Reuter & Sölter endet am 31.12.',
        validUntil: '2026-12-31',
        amount: 248_000,
        nudges: 2,
        detail: '2.480 €, 2× erinnert',
        canFollowUp: true,
        href: '/angebote/q-reuter/nachfassen',
      },
    ],
    sinceYesterday: [
      { key: 'pay:1', kind: 'payment', title: '640 € eingegangen', subtitle: 'Familie Osterhoff', href: '/rechnungen/inv-1', count: null },
      { key: 'form:1', kind: 'form', title: 'Fragebogen ausgefüllt', subtitle: 'Lang & Voss', href: '/auftraege/p-lang/frageboegen', count: null },
      { key: 'fav:1', kind: 'favorites', title: '18 Favoriten markiert', subtitle: 'Galerie Koch & Frey', href: '/galerien/g-koch', count: 18 },
    ],
    thisWeek: [
      { date: '2026-12-29', items: [{ key: 'w-1', title: 'Galerie Haas abgeben', time: null, href: '/galerien/g-haas' }] },
      { date: '2026-12-31', items: [{ key: 'w-2', title: 'Angebot Reuter endet', time: null, href: '/angebote/q-reuter' }] },
    ],
    emptyPipeline: null,
  },
} satisfies Meta<typeof Uebersicht>

export default meta
type Story = StoryObj<typeof meta>

export const VollerTag: Story = {}

export const KeinTermin: Story = {
  args: {
    state: 'no_shoot',
    day: {
      todayShoots: [],
      nextShoot: {
        date: '2027-01-09',
        time: '14:00',
        title: 'Taufe Familie Lorenz',
        venue: 'Jena',
        href: '/auftraege/p-lorenz/shootings',
      },
      laterWork: [
        {
          key: 'gal:g-haas',
          title: 'Galerie Haas fertigstellen',
          subtitle: '212 Bilder, fällig am 29.12.',
          href: '/galerien/g-haas',
          actionLabel: 'Weitermachen',
          assetCount: 212,
        },
      ],
    },
  },
}

export const PipelineLeer: Story = {
  args: {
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
        { date: '2027-01-30', href: '/shootings/neu?datum=2027-01-30' },
      ],
    },
  },
}
