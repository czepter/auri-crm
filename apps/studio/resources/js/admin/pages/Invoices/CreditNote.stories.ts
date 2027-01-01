import type { Meta, StoryObj } from '@storybook/vue3-vite'
import CreditNote from './CreditNote.vue'

const letterEditor = {
  palette: [
    { type: 'paragraph', group: 'text', label: 'Absatz', inline: false },
    { type: 'header', group: 'text', label: 'Überschrift', inline: false },
    { type: 'list', group: 'text', label: 'Liste', inline: false },
  ],
  mergeFields: [
    { path: 'contact.name', sample: 'Marie Fuhrmann' },
    { path: 'creditNote.number', sample: 'GS-2026-1' },
    { path: 'creditNote.invoiceNumber', sample: 'RE-2026-5' },
  ],
}

const meta = {
  title: 'Bildschirme/Rechnungen/Gutschrift',
  component: CreditNote,
  parameters: { layout: 'fullscreen', url: '/rechnungen/in-5/gutschrift/neu', page: { letterEditor } },
  args: {
    invoice: {
      row: {
        id: 'in-5',
        number: 'RE-2026-5',
        issuedOn: '2026-11-02',
        projectId: 'p-fuhrmann',
        projectName: 'Hochzeit Marie & Adrian',
        contact: 'Marie Fuhrmann',
        amount: 68_500,
        paidAmount: 68_500,
        openAmount: 0,
        overdueAmount: 0,
        credited: 0,
        dueOn: '2026-11-16',
        status: 'paid',
        statusLabel: 'Bezahlt',
        overdueDays: null,
        settledOn: null,
        cancelledOn: null,
        sentOn: '2026-11-02',
        viewedOn: null,
        views: [],
        hasDocument: true,
        imported: false,
        fileName: null,
        openInstallments: [],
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
        reminderInstallmentId: null,
        hasPendingStripePayment: false,
        mailRecipientName: 'Marie Fuhrmann',
        mailRecipientEmail: 'marie.fuhrmann@example.de',
        mailBlocker: null,
        legacyReminded: false,
        automationInstallmentId: null,
        automationPausedAt: null,
        secondReminderDraftPending: false,
        refunded: 0,
        refundable: 68_500,
      },
      recipient: 'Marie Fuhrmann',
      quoteId: 'q-3',
      quoteNumber: 'AN-2026-3',
      items: [
        { position: 1, title: 'Restzahlung', description: null, quantity: 1, unitPrice: 29_500, total: 29_500, gross: 29_500 },
        { position: 2, title: 'Album', description: 'Leinen, 30 x 30 cm', quantity: 1, unitPrice: 39_000, total: 39_000, gross: 39_000 },
      ],
      net: 68_500,
      vat: 0,
      gross: 68_500,
      vatRate: '0 %',
      taxLines: [{ rate: 0, net: 29_500, vat: 0 }],
      timeline: [{ kind: 'created', on: '2026-11-02', detail: null, amount: null, count: null, href: null, next: false, id: null }],
      undoablePaymentId: null,
      undatedTickId: null,
      editableTicks: [],
      undoablePayments: [],
      portalUrl: null,
      stripeRefundReviewNeeded: false,
      hasStripePayment: false,
      offsetAmount: 0,
    },
    creditable: 68_500,
    draft: null,
    draftState: {
      creditFreeOnly: false,
      refundAmount: 68_500,
      creditFullRemainder: false,
      positions: [1, 2],
      amount: 68_500,
      effectiveRefundAmount: 68_500,
      over: false,
      stripeRefundAmount: null,
    },
    studioName: '50mm freunde',
  },
} satisfies Meta<typeof CreditNote>

export default meta
type Story = StoryObj<typeof meta>

export const Leer: Story = {}

/** Schon teilweise gutgeschrieben: mehr als der Rest lässt sich nicht stellen. */
export const UeberRest: Story = {
  args: {
    creditable: 39_000,
    draftState: {
      creditFreeOnly: false,
      refundAmount: 39_000,
      creditFullRemainder: false,
      positions: [1, 2],
      amount: 68_500,
      effectiveRefundAmount: 68_500,
      over: true,
      stripeRefundAmount: null,
    },
  },
}

export const MitEntwurf: Story = {
  args: {
    draft: { taken: [false, true], issued_on: '2026-11-10', reason: 'Album nicht geliefert', intro: '', outro: '', send: false },
    draftState: {
      creditFreeOnly: false,
      refundAmount: 68_500,
      creditFullRemainder: false,
      positions: [2],
      amount: 39_000,
      effectiveRefundAmount: 39_000,
      over: false,
      stripeRefundAmount: null,
    },
  },
}
