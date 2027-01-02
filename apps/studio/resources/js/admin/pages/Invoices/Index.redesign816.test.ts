// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import InvoiceReminderDrawer from '@/admin/components/payments/InvoiceReminderDrawer.vue'
import Index from './Index.vue'

type PostOptions = {
  preserveScroll?: boolean
  onSuccess?: () => void
  onError?: (errors: Record<string, string>) => void
}

const post = vi.hoisted(() => vi.fn())

vi.mock('vue-sonner', () => ({
  toast: { error: vi.fn(), success: vi.fn() },
  Toaster: { render: () => null },
}))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  inertia.setPage({
    auth: { user: { name: 'Christian Bergmann' }, can: ['manage_contracts'] },
    nav: {},
    brand: 'Atelier Nordlicht',
    recent: [],
  }, '/rechnungen?filter=credits')
  return {
    ...inertia,
    useForm: <T extends Record<string, unknown>>(initialData: T) => {
      const form = inertia.useForm(initialData)
      let transformer: ((data: T) => unknown) | null = null

      return Object.assign(form, {
        transform: (fn: (data: T) => unknown) => {
          transformer = fn
          return form
        },
        post: (url: string, options: PostOptions = {}) => {
          const raw = form.data() as T
          const payload = transformer ? transformer(raw) : raw
          transformer = null
          post(url, payload, { preserveScroll: options.preserveScroll })
          options.onSuccess?.()
        },
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

describe('AURIC-816 Board 42 InstallmentPaidDialog', () => {
  it('omits the AI-slop notice block, posts to invoice payment route with send_thanks, and exposes partial payment mail preview', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        open: true,
        bare: true,
        invoiceId: 'inv-816',
        installmentId: 'ra-816',
        subject: 'RE-2026-14',
        recipient: 'Lena Meier',
        recipientEmail: 'lena@example.test',
        remaining: 39_000,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog.textContent).not.toContain('Danach ist die Rechnung bezahlt')
    expect(dialog.textContent).not.toContain('Die offene Erinnerung verschwindet aus deinem Start')
    expect(dialog.textContent).toContain('Kurz bedanken')
    expect(dialog.textContent).toContain('Lena Meier')

    const amountInput = dialog.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    amountInput.value = '150,00'
    amountInput.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()

    expect(dialog.textContent).toContain('240,00')

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith(
      '/rechnungen/inv-816/zahlung',
      expect.objectContaining({
        amount: 15_000,
        expected_remaining: 39_000,
        send_thanks: true,
      }),
      { preserveScroll: true },
    )
    app.unmount()
  })

  it('allows unchecking the thank-you mail before saving', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        open: true,
        bare: true,
        invoiceId: 'inv-816',
        installmentId: 'ra-816',
        subject: 'RE-2026-14',
        recipient: 'Lena Meier',
        recipientEmail: 'lena@example.test',
        remaining: 39_000,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    const checkbox = dialog.querySelector<HTMLButtonElement | HTMLInputElement>('[role="checkbox"], input[type="checkbox"]')!
    checkbox.click()
    await settle()

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith(
      '/rechnungen/inv-816/zahlung',
      expect.objectContaining({
        send_thanks: false,
      }),
      { preserveScroll: true },
    )
    app.unmount()
  })
})

describe('AURIC-816 Boards 02/03/10 InvoiceReminderDrawer', () => {
  it('loads preview, allows editing text, sends 1st reminder, transitions to Board 03 timeline, and toggles rate automation pause', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          installmentId: 'ra-816',
          installmentLabel: 'Anzahlung',
          amount: 119_000,
          openAmount: 119_000,
          dueOn: '2026-12-25',
          overdueDays: 3,
          sentOn: '2026-12-10',
          viewedOn: '2026-12-11',
          recipientName: 'Meier & Kowalski',
          recipientEmail: 'lena.meier@example.com',
          blocker: null,
          hasPendingStripePayment: false,
          subject: 'Kleine Erinnerung zur Anzahlung',
          message: 'Liebe Lena, die Anzahlung war fällig.',
          sendToken: 'tok-ui-1',
          firstReminderSentAt: null,
          secondReminderSentAt: null,
          reminderPausedAt: null,
          reminderEscalatedAt: null,
          nextReminderOn: null,
          escalateOn: null,
          portalVisible: true,
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          sent: true,
          installmentId: 'ra-816',
          recipientEmail: 'lena.meier@example.com',
          firstReminderSentAt: '2026-12-28T19:30:00+01:00',
          secondReminderSentAt: null,
          reminderPausedAt: null,
          reminderEscalatedAt: null,
          nextReminderOn: '2027-01-04',
          escalateOn: '2027-01-11',
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          installmentId: 'ra-816',
          reminderPausedAt: '2026-12-28T19:31:00+01:00',
          nextReminderOn: null,
          escalateOn: null,
        }),
      })

    vi.stubGlobal('fetch', fetchMock)

    const invoice: App.Payments.Data.InvoiceRowData = {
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
      openInstallments: [{ id: 'ra-816', remaining: 119_000 }],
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
      reminderInstallmentId: 'ra-816',
      hasPendingStripePayment: false,
      mailRecipientName: 'Meier & Kowalski',
      mailRecipientEmail: 'lena.meier@example.com',
      mailBlocker: null,
      legacyReminded: false,
      automationInstallmentId: null,
      automationPausedAt: null,
      secondReminderDraftPending: false,
      refunded: 0,
      refundable: 0,
    }

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InvoiceReminderDrawer, {
        open: true,
        invoice,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog.textContent).toContain('Kleine Erinnerung zur Anzahlung')
    expect(dialog.textContent).toContain('lena.meier@example.com')

    const sendButton = [...dialog.querySelectorAll('button')].find((b) => b.textContent?.includes('Erinnerung senden'))!
    sendButton.click()
    await settle()

    expect(dialog.textContent).toContain('Erinnerung ist unterwegs')
    expect(dialog.textContent).toContain('04.01.2027')
    expect(dialog.textContent).toContain('11.01.2027')
    expect(dialog.textContent).toContain('Automatik für diese Rate anhalten')

    const pauseButton = [...dialog.querySelectorAll('button')].find((b) => b.textContent?.includes('Automatik für diese Rate anhalten'))!
    pauseButton.click()
    await settle()

    expect(dialog.textContent).toContain('Angehalten')
    expect(dialog.textContent).toContain('Automatik fortsetzen')

    vi.unstubAllGlobals()
    app.unmount()
  })

  it('T-F13d: renders Verworfen under Zweite Erinnerung when the 2nd-reminder draft was discarded', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce({
      ok: true,
      json: async () => ({
        installmentId: 'ra-discarded',
        installmentLabel: 'Anzahlung',
        amount: 50_000,
        openAmount: 50_000,
        dueOn: '2026-12-01',
        overdueDays: 10,
        sentOn: '2026-11-15',
        viewedOn: null,
        recipientName: 'Anna Test',
        recipientEmail: 'anna@example.test',
        blocker: null,
        hasPendingStripePayment: false,
        subject: 'Erinnerung',
        message: 'Text',
        sendToken: 'tok-d-1',
        firstReminderSentAt: '2026-12-05T10:00:00+01:00',
        secondReminderSentAt: null,
        secondReminderDraftStatus: 'discarded',
        reminderPausedAt: null,
        reminderEscalatedAt: null,
        nextReminderOn: null,
        escalateOn: '2026-12-19',
        portalVisible: false,
      }),
    }))

    const invoice: App.Payments.Data.InvoiceRowData = {
      id: 'inv-disc',
      number: 'RE-2026-99',
      issuedOn: '2026-11-15',
      projectId: 'p-1',
      projectName: 'Hochzeit Anna',
      contact: 'Anna Test',
      amount: 50_000,
      paidAmount: 0,
      openAmount: 50_000,
      overdueAmount: 50_000,
      credited: 0,
      dueOn: '2026-12-01',
      status: 'overdue',
      statusLabel: 'Überfällig',
      overdueDays: 10,
      settledOn: null,
      cancelledOn: null,
      sentOn: '2026-11-15',
      viewedOn: null,
      views: [],
      hasDocument: true,
      imported: false,
      fileName: null,
      openInstallments: [{ id: 'ra-discarded', remaining: 50_000 }],
      creditNotes: [],
      hasUndatedTick: false,
      hasPaidInstallment: false,
      firstReminderSentAt: '2026-12-05T10:00:00+01:00',
      secondReminderSentAt: null,
      lastRemindedAt: '2026-12-05T10:00:00+01:00',
      reminderPausedAt: null,
      reminderEscalatedAt: null,
      nextReminderOn: null,
      escalateOn: '2026-12-19',
      reminderInstallmentId: 'ra-discarded',
      hasPendingStripePayment: false,
      mailRecipientName: 'Anna Test',
      mailRecipientEmail: 'anna@example.test',
      mailBlocker: null,
      legacyReminded: false,
      automationInstallmentId: 'ra-discarded',
      automationPausedAt: null,
      secondReminderDraftPending: false,
      refunded: 0,
      refundable: 0,
    }

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InvoiceReminderDrawer, { open: true, invoice }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog.textContent).toContain('Verworfen')

    vi.unstubAllGlobals()
    app.unmount()
  })

  it('N-05: renders Nicht über Stripe erstattet in /rechnungen?filter=credits credit note sub-row', async () => {
    const invoice: App.Payments.Data.InvoiceRowData = {
      id: 'inv-skip',
      number: 'RE-2026-77',
      issuedOn: '2026-12-01',
      projectId: 'p-1',
      projectName: 'Hochzeit Weber',
      contact: 'Elena Weber',
      amount: 100_000,
      paidAmount: 100_000,
      openAmount: 0,
      overdueAmount: 0,
      credited: 25_000,
      dueOn: '2026-12-15',
      status: 'paid',
      statusLabel: 'Bezahlt',
      overdueDays: null,
      settledOn: '2026-12-02',
      cancelledOn: null,
      sentOn: '2026-12-01',
      viewedOn: null,
      views: [],
      hasDocument: true,
      imported: false,
      fileName: null,
      openInstallments: [],
      creditNotes: [
        {
          id: 'cn-skip-1',
          number: 'GS-2026-01',
          amount: 25_000,
          refundAmount: 25_000,
          issuedOn: '2026-12-10',
          reason: 'Extern erstattet',
          hasDocument: true,
          imported: false,
          fileName: null,
          stripeRefundSkippedAt: '2026-12-10T10:00:00+01:00',
          stripeRefundSkippedByName: 'Christian Bergmann',
        },
      ],
      hasUndatedTick: false,
      hasPaidInstallment: true,
      firstReminderSentAt: null,
      secondReminderSentAt: null,
      lastRemindedAt: null,
      reminderPausedAt: null,
      reminderEscalatedAt: null,
      nextReminderOn: null,
      escalateOn: null,
      reminderInstallmentId: null,
      hasPendingStripePayment: false,
      mailRecipientName: 'Elena Weber',
      mailRecipientEmail: 'elena@example.test',
      mailBlocker: null,
      legacyReminded: false,
      automationInstallmentId: null,
      automationPausedAt: null,
      secondReminderDraftPending: false,
      refunded: 0,
      refundable: 0,
    }

    window.history.replaceState({}, '', '/rechnungen?filter=credits')
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(Index, {
        invoices: [invoice],
        drafts: [],
        creditNoteDrafts: [],
        exportYears: [],
        canUpload: false,
        canCreate: false,
        canManageContracts: true,
      }),
    })
    app.config.globalProperties.$page = {
      url: '/rechnungen?filter=credits',
      props: {
        brand: 'Atelier Nordlicht',
        brandLogo: null,
        nav: {},
        flash: {},
        auth: { user: { name: 'Christian Bergmann' }, can: ['manage_contracts'] },
      },
    } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    expect(root.textContent).toContain('Nicht über Stripe erstattet')
    expect(root.textContent).toContain('Christian Bergmann')

    app.unmount()
  })

  it('shows the due date, not the payment day, for a paid invoice', async () => {
    const invoice: App.Payments.Data.InvoiceRowData = {
      id: 'inv-skip',
      number: 'RE-2026-77',
      issuedOn: '2026-12-01',
      projectId: 'p-1',
      projectName: 'Hochzeit Weber',
      contact: 'Elena Weber',
      amount: 100_000,
      paidAmount: 100_000,
      openAmount: 0,
      overdueAmount: 0,
      credited: 25_000,
      dueOn: null,
      paidDueOn: '2026-12-15',
      status: 'paid',
      statusLabel: 'Bezahlt',
      overdueDays: null,
      settledOn: '2026-12-02',
      cancelledOn: null,
      sentOn: '2026-12-01',
      viewedOn: null,
      views: [],
      hasDocument: true,
      imported: false,
      fileName: null,
      openInstallments: [],
      creditNotes: [
        {
          id: 'cn-skip-1',
          number: 'GS-2026-01',
          amount: 25_000,
          refundAmount: 25_000,
          issuedOn: '2026-12-10',
          reason: 'Extern erstattet',
          hasDocument: true,
          imported: false,
          fileName: null,
          stripeRefundSkippedAt: '2026-12-10T10:00:00+01:00',
          stripeRefundSkippedByName: 'Christian Bergmann',
        },
      ],
      hasUndatedTick: false,
      hasPaidInstallment: true,
      firstReminderSentAt: null,
      secondReminderSentAt: null,
      lastRemindedAt: null,
      reminderPausedAt: null,
      reminderEscalatedAt: null,
      nextReminderOn: null,
      escalateOn: null,
      reminderInstallmentId: null,
      hasPendingStripePayment: false,
      mailRecipientName: 'Elena Weber',
      mailRecipientEmail: 'elena@example.test',
      mailBlocker: null,
      legacyReminded: false,
      automationInstallmentId: null,
      automationPausedAt: null,
      secondReminderDraftPending: false,
      refunded: 0,
      refundable: 0,
    }

    window.history.replaceState({}, '', '/rechnungen?filter=credits')
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(Index, {
        invoices: [invoice],
        drafts: [],
        creditNoteDrafts: [],
        exportYears: [],
        canUpload: false,
        canCreate: false,
        canManageContracts: true,
      }),
    })
    app.config.globalProperties.$page = {
      url: '/rechnungen?filter=credits',
      props: {
        brand: 'Atelier Nordlicht',
        brandLogo: null,
        nav: {},
        flash: {},
        auth: { user: { name: 'Christian Bergmann' }, can: ['manage_contracts'] },
      },
    } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    expect(root.textContent).toContain('15.12.2026')
    expect(root.textContent).not.toContain('02.12.2026')

    app.unmount()
  })
})
