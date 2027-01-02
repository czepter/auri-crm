import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Show from './Show.vue'

const meta = {
  title: 'Bildschirme/Rechnungen/Rechnung',
  component: Show,
  parameters: { layout: 'fullscreen', url: '/rechnungen/in-5' },
  args: {
    hasCreditNoteDraft: false,
    invoice: {
      row: {
        id: 'in-5',
        number: 'RE-2026-5',
        issuedOn: '2026-11-16',
        projectId: 'p-fuhrmann',
        projectName: 'Hochzeit Marie & Adrian',
        contact: 'Marie Fuhrmann',
        amount: 29_500,
        paidAmount: 0,
        openAmount: 29_500,
        overdueAmount: 0,
        credited: 0,
        dueOn: '2026-11-22',
        status: 'open',
        statusLabel: 'Offen',
        overdueDays: null,
        settledOn: null,
        cancelledOn: null,
        sentOn: null,
        viewedOn: null,
        views: [],
        hasDocument: true,
        imported: false,
        fileName: null,
        openInstallments: [{ id: 'ra-1', remaining: 29_500 }],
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
        reminderInstallmentId: 'ra-1',
        hasPendingStripePayment: false,
        mailRecipientName: 'Marie Fuhrmann',
        mailRecipientEmail: 'marie.fuhrmann@example.de',
        mailBlocker: null,
        legacyReminded: false,
        automationInstallmentId: null,
        automationPausedAt: null,
        secondReminderDraftPending: false,
        refunded: 0,
        refundable: 0,
      },
      recipient: 'Marie Fuhrmann',
      quoteId: 'q-3',
      quoteNumber: 'AN-2026-3',
      items: [{ position: 1, title: 'Reservierungsgebühr', description: null, quantity: 1, unitPrice: 29_500, total: 29_500, gross: 29_500 }],
      net: 29_500,
      vat: 0,
      gross: 29_500,
      vatRate: '0 %',
      taxLines: [{ rate: 0, net: 29_500, vat: 0 }],
      timeline: [{ kind: 'created', on: '2026-11-16', detail: null, amount: null, count: null, href: null, next: false, id: null }],
      undoablePaymentId: null,
      undatedTickId: null,
      editableTicks: [],
      undoablePayments: [],
      portalUrl: null,
      stripeRefundReviewNeeded: false,
      hasStripePayment: false,
      offsetAmount: 0,
    },
  },
} satisfies Meta<typeof Show>

export default meta
type Story = StoryObj<typeof meta>

export const Offen: Story = {}

export const GutschriftEntwurf: Story = {
  args: {
    hasCreditNoteDraft: true,
    invoice: { ...meta.args.invoice, row: { ...meta.args.invoice.row, status: 'paid', statusLabel: 'Bezahlt', paidAmount: 29_500, openAmount: 0, openInstallments: [] } },
  },
}

export const HochgeladeneGutschriften: Story = {
  args: {
    invoice: {
      ...meta.args.invoice,
      row: {
        ...meta.args.invoice.row,
        number: '2019-0114',
        issuedOn: '2019-06-21',
        amount: 238_000,
        paidAmount: 238_000,
        openAmount: 0,
        credited: 35_700,
        status: 'paid',
        statusLabel: 'Bezahlt',
        sentOn: null,
        imported: true,
        fileName: 'rechnung-2019-0114.pdf',
        openInstallments: [],
        creditNotes: [
          { id: 'gs-9', number: 'GS-2019-007', amount: 23_800, refundAmount: 0, issuedOn: '2019-08-02', reason: 'Album entfällt', hasDocument: true, imported: true, fileName: 'gutschrift.pdf', stripeRefundSkippedAt: null, stripeRefundSkippedByName: null },
          { id: 'gs-10', number: 'GS-2019-011', amount: 11_900, refundAmount: 0, issuedOn: '2019-09-12', reason: '', hasDocument: false, imported: true, fileName: null, stripeRefundSkippedAt: null, stripeRefundSkippedByName: null },
        ],
      },
    },
  },
}
