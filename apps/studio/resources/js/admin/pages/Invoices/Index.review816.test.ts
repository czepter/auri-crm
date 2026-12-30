// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import InvoiceReminderDrawer from '@/admin/components/payments/InvoiceReminderDrawer.vue'
import Index from './Index.vue'

const pageState = vi.hoisted(() => ({
  url: '/rechnungen',
  props: {
    auth: { user: { name: 'Team Nordlicht' }, can: [] },
    nav: {},
    brand: 'Atelier Nordlicht',
    recent: [],
    studioTimezone: 'Europe/Berlin',
  },
}))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    usePage: () => pageState,
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

function makeInvoiceRow(overrides: Partial<App.Payments.Data.InvoiceRowData> = {}): App.Payments.Data.InvoiceRowData {
  return {
    id: 'inv-14',
    number: 'RE-2026-14',
    issuedOn: '2026-12-10',
    projectId: 'p-1',
    projectName: 'Hochzeit Meier & Kowalski',
    contact: 'Meier & Kowalski',
    amount: 30_000,
    paidAmount: 0,
    openAmount: 30_000,
    overdueAmount: 30_000,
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
    openInstallments: [
      { id: 'ra-1', remaining: 10_000 },
      { id: 'ra-2', remaining: 20_000 },
    ],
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
    mailRecipientName: 'Meier & Kowalski',
    mailRecipientEmail: 'lena.meier@example.com',
    mailBlocker: null,
    legacyReminded: false,
    automationInstallmentId: null,
    automationPausedAt: null,
    secondReminderDraftPending: false,
    refunded: 0,
    refundable: 0,
    ...overrides,
  }
}

describe('AURIC-816 Review Fixes UI', () => {
  it('F4-UI: shows the reminded rate remaining (100,00 €) in multi-rate drawer title instead of full invoice openAmount (300,00 €)', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({
        installmentId: 'ra-1',
        installmentLabel: 'Anzahlung',
        installmentRemaining: 10_000,
        amount: 30_000,
        openAmount: 30_000,
        dueOn: '2026-12-25',
        overdueDays: 3,
        sentOn: '2026-12-10',
        viewedOn: '2026-12-11',
        recipientName: 'Meier & Kowalski',
        recipientEmail: 'lena.meier@example.com',
        blocker: null,
        hasPendingStripePayment: false,
        subject: 'Kleine Erinnerung zur Anzahlung',
        message: 'Bitte 100,00 € zahlen.',
        sendToken: 'tok-1',
        firstReminderSentAt: null,
        secondReminderSentAt: null,
        lastRemindedAt: null,
        legacyReminded: false,
        reminderPausedAt: null,
        reminderEscalatedAt: null,
        nextReminderOn: null,
        escalateOn: null,
        portalVisible: true,
        installments: [
          { id: 'ra-1', label: 'Anzahlung', remaining: 10_000, dueOn: '2026-12-25', reminded: false },
          { id: 'ra-2', label: 'Restbetrag', remaining: 20_000, dueOn: '2026-12-26', reminded: false },
        ],
      }),
    }))

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InvoiceReminderDrawer, {
        open: true,
        invoice: makeInvoiceRow(),
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    const heading = dialog.querySelector('h2')!.textContent!
    expect(heading).toContain('100,00')
    expect(heading).not.toContain('300,00')

    app.unmount()
  })

  it('F4-UI-switch: switches between open installments in multi-rate drawer and updates preview amount', async () => {
    const fetchMock = vi.fn().mockImplementation(async (url: string) => ({
      ok: true,
      json: async () => (url.includes('installment_id=ra-2')
        ? {
            installmentId: 'ra-2',
            installmentLabel: 'Restbetrag',
            installmentRemaining: 20_000,
            amount: 30_000,
            openAmount: 30_000,
            dueOn: '2026-12-26',
            overdueDays: 2,
            sentOn: '2026-12-10',
            viewedOn: '2026-12-11',
            recipientName: 'Meier & Kowalski',
            recipientEmail: 'lena.meier@example.com',
            blocker: null,
            hasPendingStripePayment: false,
            subject: 'Erinnerung Restbetrag',
            message: 'Bitte 200,00 € zahlen.',
            sendToken: 'tok-2',
            firstReminderSentAt: null,
            secondReminderSentAt: null,
            lastRemindedAt: null,
            legacyReminded: false,
            reminderPausedAt: null,
            reminderEscalatedAt: null,
            nextReminderOn: null,
            escalateOn: null,
            portalVisible: true,
            installments: [
              { id: 'ra-1', label: 'Anzahlung', remaining: 10_000, dueOn: '2026-12-25', reminded: false },
              { id: 'ra-2', label: 'Restbetrag', remaining: 20_000, dueOn: '2026-12-26', reminded: false },
            ],
          }
        : {
            installmentId: 'ra-1',
            installmentLabel: 'Anzahlung',
            installmentRemaining: 10_000,
            amount: 30_000,
            openAmount: 30_000,
            dueOn: '2026-12-25',
            overdueDays: 3,
            sentOn: '2026-12-10',
            viewedOn: '2026-12-11',
            recipientName: 'Meier & Kowalski',
            recipientEmail: 'lena.meier@example.com',
            blocker: null,
            hasPendingStripePayment: false,
            subject: 'Erinnerung Anzahlung',
            message: 'Bitte 100,00 € zahlen.',
            sendToken: 'tok-1',
            firstReminderSentAt: null,
            secondReminderSentAt: null,
            lastRemindedAt: null,
            legacyReminded: false,
            reminderPausedAt: null,
            reminderEscalatedAt: null,
            nextReminderOn: null,
            escalateOn: null,
            portalVisible: true,
            installments: [
              { id: 'ra-1', label: 'Anzahlung', remaining: 10_000, dueOn: '2026-12-25', reminded: false },
              { id: 'ra-2', label: 'Restbetrag', remaining: 20_000, dueOn: '2026-12-26', reminded: false },
            ],
          }),
    }))
    vi.stubGlobal('fetch', fetchMock)

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InvoiceReminderDrawer, {
        open: true,
        invoice: makeInvoiceRow(),
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    const rate2Btn = [...dialog.querySelectorAll('button')].find((b) => b.textContent?.includes('Restbetrag'))
    expect(rate2Btn).toBeTruthy()
    rate2Btn!.click()
    await settle()

    expect(fetchMock).toHaveBeenCalledWith(expect.stringContaining('installment_id=ra-2'), expect.anything())
    expect(dialog.querySelector('h2')!.textContent).toContain('200,00')

    app.unmount()
  })

  it('F5-UI: displays legacy reminded invoice as reminded on Index and does not offer duplicate primary Erinnern button', async () => {
    const legacyRow = makeInvoiceRow({
      lastRemindedAt: '2026-12-20T10:00:00+01:00',
      firstReminderSentAt: null,
      legacyReminded: true,
    })

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(Index, {
        invoices: [legacyRow],
        drafts: [],
        creditNoteDrafts: [],
        exportYears: [],
      }),
    })
    app.config.globalProperties.$page = pageState as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    expect(root.textContent).not.toContain('nicht erinnert')
    expect(root.textContent).toContain('Erinnert')
    const buttons = [...root.querySelectorAll('button')].map((b) => b.textContent?.trim())
    expect(buttons).not.toContain('Erinnern')
    expect(buttons).toContain('Als bezahlt markieren')

    app.unmount()
  })

  it('F5-UI-drawer: shows reminded state for legacy reminded installment without send button or auto 2nd mail promise', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({
        installmentId: 'ra-1',
        installmentLabel: 'Anzahlung',
        installmentRemaining: 10_000,
        amount: 10_000,
        openAmount: 10_000,
        dueOn: '2026-12-15',
        overdueDays: 14,
        sentOn: '2026-12-01',
        viewedOn: null,
        recipientName: 'Meier & Kowalski',
        recipientEmail: 'lena.meier@example.com',
        blocker: null,
        hasPendingStripePayment: false,
        subject: 'Erinnerung',
        message: 'Text',
        sendToken: 'tok-leg',
        firstReminderSentAt: null,
        secondReminderSentAt: null,
        lastRemindedAt: '2026-12-20T10:00:00+01:00',
        legacyReminded: true,
        reminderPausedAt: null,
        reminderEscalatedAt: null,
        nextReminderOn: null,
        escalateOn: null,
        portalVisible: true,
        installments: [],
      }),
    }))

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InvoiceReminderDrawer, {
        open: true,
        invoice: makeInvoiceRow({
          lastRemindedAt: '2026-12-20T10:00:00+01:00',
          firstReminderSentAt: null,
        }),
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog.textContent).not.toContain('Erinnerung senden')
    expect(dialog.textContent).not.toContain('Automatik für diese Rate anhalten')
    expect(dialog.textContent).toContain('Erinnert')

    app.unmount()
  })

  it('F9-UI: formats sentTimeLine using Europe/Berlin studioTimezone across UTC midnight', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    // 2026-07-15 22:30 UTC == 2026-07-16 00:30 Europe/Berlin
    vi.setSystemTime(new Date('2026-07-15T22:30:00Z'))

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({
        installmentId: 'ra-1',
        installmentLabel: 'Anzahlung',
        installmentRemaining: 10_000,
        amount: 10_000,
        openAmount: 10_000,
        dueOn: '2026-07-15',
        overdueDays: 1,
        sentOn: '2026-07-10',
        viewedOn: null,
        recipientName: 'Meier & Kowalski',
        recipientEmail: 'lena.meier@example.com',
        blocker: null,
        hasPendingStripePayment: false,
        subject: 'Erinnerung',
        message: 'Text',
        sendToken: 'tok-tz',
        firstReminderSentAt: '2026-07-16T00:15:00+02:00',
        secondReminderSentAt: null,
        lastRemindedAt: '2026-07-16T00:15:00+02:00',
        legacyReminded: false,
        reminderPausedAt: null,
        reminderEscalatedAt: null,
        nextReminderOn: '2026-07-23',
        escalateOn: '2026-07-30',
        portalVisible: true,
        installments: [],
      }),
    }))

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InvoiceReminderDrawer, {
        open: true,
        invoice: makeInvoiceRow({
          firstReminderSentAt: '2026-07-16T00:15:00+02:00',
          lastRemindedAt: '2026-07-16T00:15:00+02:00',
        }),
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog.textContent).toContain('Heute, 00:15 Uhr')

    app.unmount()
  })

  it('N2-UI: keeps Automatik anhalten available in row menu on a 2-rate invoice when rate 1 is reminded and rate 2 is still unreminded', async () => {
    const multiRateRow = makeInvoiceRow({
      reminderInstallmentId: 'ra-2',
      firstReminderSentAt: null,
      automationInstallmentId: 'ra-1',
      automationPausedAt: null,
    })

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(Index, {
        invoices: [multiRateRow],
        drafts: [],
        creditNoteDrafts: [],
        exportYears: [],
      }),
    })
    app.config.globalProperties.$page = pageState as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const moreButton = root.querySelector<HTMLButtonElement>('button[aria-label="Weitere Aktionen"]')!
    expect(moreButton).toBeTruthy()
    moreButton.click()
    await settle()

    expect(document.body.textContent).toContain('Automatik anhalten')

    app.unmount()
  })

  it('stacks customer and project links in a vertical wrapper instead of direct table-cell anchor siblings', async () => {
    const row = makeInvoiceRow({
      contact: 'Meier & Kowalski',
      projectId: 'p-1',
      projectName: 'Hochzeit Meier & Kowalski',
    })

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(Index, {
        invoices: [row],
        drafts: [],
        creditNoteDrafts: [],
        exportYears: [],
      }),
    })
    app.config.globalProperties.$page = pageState as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const nameCell = root.querySelector<HTMLElement>('tbody td[data-slot="table-cell"]')!
    expect(nameCell).toBeTruthy()
    // Must not render two direct `> a` children (admin.css forces `[data-slot="table-cell"] > a` to inline-flex).
    const directAnchors = [...nameCell.children].filter((el) => el.tagName === 'A')
    expect(directAnchors).toHaveLength(0)

    const links = nameCell.querySelectorAll('a')
    expect(links).toHaveLength(2)
    expect(links[0].textContent?.trim()).toBe('Meier & Kowalski')
    expect(links[1].textContent?.trim()).toBe('Hochzeit Meier & Kowalski')
    expect(links[0].parentElement?.className).toContain('flex-col')

    app.unmount()
  })
})
