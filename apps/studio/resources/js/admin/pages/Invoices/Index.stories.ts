import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Index from './Index.vue'

/*
 * #480: die Rechnung als eigenes Dokument. Die Zeile darunter ist ihre
 * Gutschrift — sie steht hier mit, weil der Betrag der Rechnung sonst etwas
 * behauptet, was nicht mehr stimmt.
 */
const page = {
  auth: {
    user: { id: 'u1', name: 'Christian Zepter', email: 'christian@atelier-nordlicht.de' },
    can: ['manage_contracts', 'manage_quotes'] as App.Enums.Capability[],
  },
}

const meta = {
  title: 'Bildschirme/Rechnungen',
  component: Index,
  parameters: { layout: 'fullscreen', url: '/rechnungen', page },
  args: {
    exportYears: [2026, 2025],
    creditNoteDrafts: [{ invoiceId: 'in-14', updatedOn: '2026-11-15', amount: 5_000 }],
    drafts: [
      { id: 'dr-1', recipient: 'Marie Fuhrmann', projectName: 'Hochzeit Marie & Adrian', updatedOn: '2026-11-14', dueOn: '2026-11-28', amount: 120_000 },
      { id: 'dr-2', recipient: 'Jonas Gast', projectName: null, updatedOn: '2026-11-12', dueOn: null, amount: 2_000 },
    ],
    invoices: [
      {
        id: 'in-14',
        number: 'RE-2026-014',
        issuedOn: '2026-09-04',
        projectId: 'p-rahn',
        projectName: 'Rahn, Marie & Jonas',
        contact: 'Marie Rahn',
        amount: 150_000,
        paidAmount: 140_000,
        openAmount: 10_000,
        overdueAmount: 0,
        credited: 10_000,
        dueOn: '2026-09-18',
        status: 'partial',
        statusLabel: 'Teilweise bezahlt',
        overdueDays: null,
        settledOn: null,
        cancelledOn: null,
        sentOn: '2026-09-04',
        viewedOn: '2026-09-05',
        views: [{ id: 'dv-1', viewedAt: '2026-09-05T08:12:00+02:00', via: 'portal', device: 'iPhone · Safari', network: '3fa91c', counts: true }],
        hasDocument: true,
        imported: false,
        fileName: null,
        openInstallments: [{ id: 'ra-2', remaining: 10_000 }],
        creditNotes: [
          {
            id: 'gs-2',
            number: 'GS-2026-002',
            amount: 10_000,
            issuedOn: '2026-09-11',
            reason: 'Zweite Kamera nicht erbracht',
            hasDocument: true,
            imported: false,
            fileName: null,
          },
        ],
        hasUndatedTick: false,
        hasPaidInstallment: false,
      },
      {
        id: 'in-15',
        number: 'RE-2026-015',
        issuedOn: '2026-09-15',
        projectId: 'p-brandt',
        projectName: 'Brandt, Familie',
        contact: 'Lena Brandt',
        amount: 90_000,
        paidAmount: 30_000,
        openAmount: 60_000,
        overdueAmount: 0,
        credited: 0,
        dueOn: '2026-09-29',
        status: 'partial',
        statusLabel: 'Teilweise bezahlt',
        overdueDays: null,
        settledOn: null,
        cancelledOn: null,
        sentOn: '2026-09-15',
        viewedOn: null,
        views: [],
        hasDocument: true,
        imported: false,
        fileName: null,
        openInstallments: [{ id: 'ra-3', remaining: 60_000 }],
        creditNotes: [],
        hasUndatedTick: false,
        hasPaidInstallment: false,
      },
      {
        id: 'in-16',
        number: 'RE-2026-016',
        issuedOn: '2026-08-20',
        projectId: null,
        projectName: null,
        contact: 'Jonas Gast',
        amount: 35_700,
        paidAmount: 0,
        openAmount: 35_700,
        overdueAmount: 35_700,
        credited: 0,
        dueOn: '2026-09-03',
        status: 'overdue',
        statusLabel: 'Überfällig',
        overdueDays: 14,
        settledOn: null,
        cancelledOn: null,
        sentOn: '2026-08-20',
        viewedOn: '2026-08-21',
        views: [{ id: 'dv-2', viewedAt: '2026-08-21T19:40:00+02:00', via: 'portal', device: 'Mac · Chrome', network: 'b27e04', counts: true }],
        hasDocument: true,
        imported: false,
        fileName: null,
        openInstallments: [{ id: 'ra-4', remaining: 35_700 }],
        creditNotes: [],
        hasUndatedTick: false,
        hasPaidInstallment: false,
      },
    ],
  },
} satisfies Meta<typeof Index>

export default meta

type Story = StoryObj<typeof meta>

export const Liste: Story = {}

const imported = {
  ...meta.args.invoices[0],
  id: 'in-9',
  number: '2019-0114',
  issuedOn: '2019-06-21',
  projectId: null,
  projectName: null,
  amount: 238_000,
  paidAmount: 238_000,
  openAmount: 0,
  overdueAmount: 0,
  credited: 35_700,
  status: 'paid',
  statusLabel: 'Bezahlt',
  sentOn: null,
  viewedOn: null,
  views: [],
  imported: true,
  fileName: 'rechnung-2019-0114.pdf',
  openInstallments: [],
  creditNotes: [
    { id: 'gs-9', number: 'GS-2019-007', amount: 23_800, issuedOn: '2019-08-02', reason: 'Album entfällt', hasDocument: true, imported: true, fileName: 'gutschrift.pdf' },
    { id: 'gs-10', number: 'GS-2019-011', amount: 11_900, issuedOn: '2019-09-12', reason: '', hasDocument: false, imported: true, fileName: null },
  ],
}

export const HochgeladeneGutschriften: Story = {
  parameters: { url: '/rechnungen?filter=credits' },
  args: { invoices: [...meta.args.invoices, imported] },
}

export const Leer: Story = {
  args: { invoices: [], drafts: [], exportYears: [] },
}
