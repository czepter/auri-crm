// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import BookingResultPanel from './BookingResultPanel.vue'
import BookingWorkspace from './BookingWorkspace.vue'

vi.mock('@inertiajs/vue3', async () => {
  const { defineComponent } = await import('vue')
  return {
    Link: defineComponent({
      props: { href: { type: String, required: true } },
      template: '<a :href="href"><slot /></a>',
    }),
    router: {
      visit: vi.fn(),
      reload: vi.fn(),
    },
  }
})

type BookingPreview = {
  quoteId: string
  quoteNumber: string | null
  quoteGross: number
  quoteOpenGross: number
  acceptedAt: string | null
  primaryDate: string | null
  alreadyBookedConflicts: App.Crm.Data.DateConflictData[]
  competingInquiries: { id: string; name: string; date: string | null; hasEmail: boolean }[]
  deposit: {
    selectable: boolean
    source: 'stages' | 'studio_percentage' | 'none'
    percentage: number | null
    amount: number | null
    restAmount: number | null
    installments: { label: string; amount: number }[]
    alreadyBilled: boolean
    missingInvoiceData: string[]
    reason: string | null
  }
  confirmation: {
    selectable: boolean
    recipientName: string | null
    recipientEmail: string | null
    blocker: string | null
  }
  contractRequired: boolean
}

function makeBooking(overrides: Partial<BookingPreview> = {}): BookingPreview {
  return {
    quoteId: 'quote-1',
    quoteNumber: 'AN-1001',
    quoteGross: 416500,
    quoteOpenGross: 416500,
    acceptedAt: '2026-12-29T09:00:00+00:00',
    primaryDate: '2027-06-12',
    alreadyBookedConflicts: [],
    competingInquiries: [
      { id: 'case-comp', name: 'Hochzeit Clara & David', date: '2027-06-12', hasEmail: true },
    ],
    deposit: {
      selectable: true,
      source: 'stages',
      percentage: null,
      amount: 125000,
      restAmount: 291500,
      installments: [
        { label: 'Anzahlung', amount: 125000 },
        { label: 'Restbetrag', amount: 291500 },
      ],
      alreadyBilled: false,
      missingInvoiceData: [],
      reason: null,
    },
    confirmation: {
      selectable: true,
      recipientName: 'Anna Beispiel',
      recipientEmail: 'anna@example.test',
      blocker: null,
    },
    contractRequired: false,
    ...overrides,
  }
}

let container: HTMLElement
let app: ReturnType<typeof createApp> | null = null

function mountWorkspace(props: { canBook?: boolean; canManageSettings?: boolean; booking?: BookingPreview } = {}) {
  const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
  app = createApp(BookingWorkspace, {
    leadId: 'case-1',
    leadName: 'Hochzeit Anna & Ben',
    canBook: props.canBook ?? true,
    canManageSettings: props.canManageSettings ?? (props.canBook ?? true),
    booking: props.booking ?? makeBooking(),
  })
  app.use(i18n)
  app.mount(container)
}

beforeEach(() => {
  container = document.createElement('div')
  document.body.appendChild(container)
})

afterEach(() => {
  app?.unmount()
  app = null
  container.remove()
  vi.restoreAllMocks()
})

describe('BookingWorkspace', () => {
  it('shows booked-day warning before booking and keeps calendar mandatory while other parts are deselectable', async () => {
    mountWorkspace({
      booking: makeBooking({
        alreadyBookedConflicts: [
          {
            source: 'shoot',
            projectId: 'case-other',
            projectName: 'Hochzeit schon gebucht',
            venue: 'Hof Eggers',
            kind: 'Hochzeit',
            label: null,
            personId: null,
            booked: true,
          },
        ],
      }),
    })
    await nextTick()

    const alert = container.querySelector('[data-slot="booking-date-conflict"]')
    expect(alert).not.toBeNull()
    expect(alert?.textContent).toContain('Hochzeit schon gebucht')

    const calendarRow = container.querySelector('[data-step="calendar"]')
    expect(calendarRow).not.toBeNull()
    expect(calendarRow?.querySelector('input[type="checkbox"]')).toBeNull()

    const depositBox = container.querySelector<HTMLInputElement>('input[data-option="create_deposit"]')
    const confirmationBox = container.querySelector<HTMLInputElement>('input[data-option="send_confirmation"]')
    const declineBox = container.querySelector<HTMLInputElement>('input[data-option="create_decline_drafts"]')

    expect(depositBox?.checked).toBe(true)
    expect(confirmationBox?.checked).toBe(true)
    expect(declineBox?.checked).toBe(true)

    const laterLink = container.querySelector('a[data-action="later"]')
    expect(laterLink?.getAttribute('href')).toBe('/anfragen')
  })

  it('disables deposit checkbox with hint when no stages or percentage exist, while keeping book button enabled', async () => {
    mountWorkspace({
      booking: makeBooking({
        deposit: {
          selectable: false,
          source: 'none',
          percentage: null,
          amount: null,
          restAmount: null,
          installments: [],
          alreadyBilled: false,
          missingInvoiceData: [],
          reason: 'no_deposit_rule',
        },
      }),
    })
    await nextTick()

    const depositBox = container.querySelector<HTMLInputElement>('input[data-option="create_deposit"]')
    const submitBtn = container.querySelector<HTMLButtonElement>('button[data-action="book"]')

    expect(depositBox?.disabled).toBe(true)
    expect(depositBox?.checked).toBe(false)
    expect(container.querySelector('[data-slot="deposit-hint"]')).not.toBeNull()
    expect(submitBtn?.disabled).toBe(false)
  })

  it('hides booking submit for non-admin users', async () => {
    mountWorkspace({ canBook: false })
    await nextTick()

    expect(container.querySelector('button[data-action="book"]')).toBeNull()
    expect(container.querySelector('[data-slot="booking-admin-only"]')).not.toBeNull()
  })

  it('displays partial success with retry button when confirmation fails and retries on click', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            caseId: 'case-1',
            projectHref: '/auftraege/case-1',
            booked: true,
            contractRequired: false,
            contractHref: '/auftraege/case-1/vertrag',
            steps: {
              calendar: { status: 'done', alreadyDone: false, date: '2027-06-12' },
              deposit: {
                status: 'done',
                alreadyDone: false,
                reason: null,
                message: null,
                missingFields: [],
                invoiceId: 'inv-1',
                invoiceNumber: 'RE-2026-0001',
                amount: 125000,
                installments: [],
              },
              confirmation: {
                status: 'failed',
                alreadyDone: false,
                reason: 'delivery_failed',
                message: 'SMTP Fehler',
                retryable: true,
              },
              declineDrafts: {
                status: 'done',
                alreadyDone: false,
                reason: null,
                created: 1,
                existing: 0,
                drafts: [{ id: 'run-1', caseId: 'case-comp', caseName: 'Hochzeit Clara & David', href: '/posteingang/entwuerfe?entwurf=run-1' }],
              },
            },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        ),
      )
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            caseId: 'case-1',
            projectHref: '/auftraege/case-1',
            booked: true,
            contractRequired: false,
            contractHref: '/auftraege/case-1/vertrag',
            steps: {
              calendar: { status: 'done', alreadyDone: true, date: '2027-06-12' },
              deposit: {
                status: 'done',
                alreadyDone: true,
                reason: null,
                message: null,
                missingFields: [],
                invoiceId: 'inv-1',
                invoiceNumber: 'RE-2026-0001',
                amount: 125000,
                installments: [],
              },
              confirmation: {
                status: 'done',
                alreadyDone: false,
                reason: null,
                message: null,
                retryable: false,
              },
              declineDrafts: {
                status: 'done',
                alreadyDone: true,
                reason: null,
                created: 0,
                existing: 1,
                drafts: [{ id: 'run-1', caseId: 'case-comp', caseName: 'Hochzeit Clara & David', href: '/posteingang/entwuerfe?entwurf=run-1' }],
              },
            },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        ),
      )

    mountWorkspace()
    await nextTick()

    container.querySelector<HTMLButtonElement>('button[data-action="book"]')?.click()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await nextTick()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(container.querySelector('[data-result-step="confirmation"]')?.getAttribute('data-status')).toBe('failed')
    expect(container.textContent).toContain('SMTP Fehler')

    const retryBtn = container.querySelector<HTMLButtonElement>('button[data-action="retry"]')
    expect(retryBtn).not.toBeNull()
    retryBtn?.click()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await nextTick()

    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(container.querySelector('[data-result-step="confirmation"]')?.getAttribute('data-status')).toBe('done')
    expect(container.querySelector('button[data-action="retry"]')).toBeNull()
  })

  it('links missing_invoice_data to /einstellungen/allgemein, no_deposit_rule to /einstellungen/zahlung, and hides settings links without manage_settings', async () => {
    mountWorkspace({
      canBook: true,
      canManageSettings: true,
      booking: makeBooking({
        deposit: {
          selectable: false,
          source: 'stages',
          percentage: null,
          amount: 125000,
          restAmount: 291500,
          installments: [],
          alreadyBilled: false,
          missingInvoiceData: ['bank_iban', 'tax_number'],
          reason: 'missing_invoice_data',
        },
      }),
    })
    await nextTick()

    const profileLink = container.querySelector('[data-slot="deposit-hint"] a')
    expect(profileLink?.getAttribute('href')).toBe('/einstellungen/allgemein')

    app?.unmount()
    mountWorkspace({
      canBook: true,
      canManageSettings: true,
      booking: makeBooking({
        deposit: {
          selectable: false,
          source: 'none',
          percentage: null,
          amount: null,
          restAmount: null,
          installments: [],
          alreadyBilled: false,
          missingInvoiceData: [],
          reason: 'no_deposit_rule',
        },
      }),
    })
    await nextTick()

    const paymentLink = container.querySelector('[data-slot="deposit-hint"] a')
    expect(paymentLink?.getAttribute('href')).toBe('/einstellungen/zahlung')

    app?.unmount()
    mountWorkspace({
      canBook: false,
      canManageSettings: false,
      booking: makeBooking({
        deposit: {
          selectable: false,
          source: 'stages',
          percentage: null,
          amount: 125000,
          restAmount: 291500,
          installments: [],
          alreadyBilled: false,
          missingInvoiceData: ['bank_iban'],
          reason: 'missing_invoice_data',
        },
      }),
    })
    await nextTick()

    expect(container.querySelector('[data-slot="deposit-hint"] a')).toBeNull()
  })

  it('omits reassurance copy on decline drafts and disables decline checkbox when competitors have no email', async () => {
    expect('stepDeclineDraftsHint' in (de.bookingFlow as Record<string, unknown>)).toBe(false)

    const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(
        JSON.stringify({
          caseId: 'case-1',
          projectHref: '/auftraege/case-1',
          booked: true,
          contractRequired: false,
          contractHref: '/auftraege/case-1/vertrag',
          options: {
            quote_id: 'quote-1',
            create_deposit: true,
            send_confirmation: true,
            create_decline_drafts: false,
          },
          steps: {
            calendar: { status: 'done', alreadyDone: false, date: '2027-06-12' },
            deposit: {
              status: 'done',
              alreadyDone: false,
              reason: null,
              message: null,
              retryable: false,
              missingFields: [],
              invoiceId: 'inv-1',
              invoiceNumber: 'RE-2026-0001',
              amount: 125000,
              installments: [],
            },
            confirmation: { status: 'done', alreadyDone: false, reason: null, message: null, retryable: false },
            declineDrafts: { status: 'skipped', alreadyDone: false, reason: 'deselected', message: null, retryable: false, created: 0, existing: 0, drafts: [] },
          },
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } },
      ),
    )

    mountWorkspace({
      booking: makeBooking({
        competingInquiries: [
          { id: 'case-no-mail', name: 'Anfrage ohne Mail', date: '2027-06-12', hasEmail: false },
        ],
      }),
    })
    await nextTick()

    expect(container.textContent).not.toContain('ohne automatischen Versand')
    const declineBox = container.querySelector<HTMLInputElement>('input[data-option="create_decline_drafts"]')
    expect(declineBox?.disabled).toBe(true)
    expect(declineBox?.checked).toBe(false)

    container.querySelector<HTMLButtonElement>('button[data-action="book"]')?.click()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await nextTick()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const payload = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body ?? '{}'))
    expect(payload.quote_id).toBe('quote-1')
    expect(payload.create_decline_drafts).toBe(false)
  })

  it('shows retry button on failed deposit or declineDrafts steps and lets BookingResultPanel retry on /auftraege/{case}', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(
        JSON.stringify({
          caseId: 'case-1',
          projectHref: '/auftraege/case-1',
          booked: true,
          contractRequired: false,
          contractHref: '/auftraege/case-1/vertrag',
          options: {
            quote_id: 'quote-1',
            create_deposit: true,
            send_confirmation: true,
            create_decline_drafts: true,
          },
          steps: {
            calendar: { status: 'done', alreadyDone: true, date: '2027-06-12' },
            deposit: {
              status: 'done',
              alreadyDone: false,
              reason: null,
              message: null,
              retryable: false,
              missingFields: [],
              invoiceId: 'inv-1',
              invoiceNumber: 'RE-2026-0001',
              amount: 125000,
              installments: [],
            },
            confirmation: { status: 'done', alreadyDone: false, reason: null, message: null, retryable: false },
            declineDrafts: { status: 'done', alreadyDone: false, reason: null, message: null, retryable: false, created: 1, existing: 0, drafts: [] },
          },
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } },
      ),
    )

    const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
    app = createApp(BookingResultPanel, {
      result: {
        caseId: 'case-1',
        projectHref: '/auftraege/case-1',
        booked: true,
        contractRequired: false,
        contractHref: '/auftraege/case-1/vertrag',
        options: {
          quote_id: 'quote-1',
          create_deposit: true,
          send_confirmation: true,
          create_decline_drafts: true,
        },
        steps: {
          calendar: { status: 'done', alreadyDone: false, date: '2027-06-12' },
          deposit: {
            status: 'failed',
            alreadyDone: false,
            reason: 'error',
            message: 'Nummernkreis blockiert',
            retryable: true,
            missingFields: [],
            invoiceId: null,
            invoiceNumber: null,
            amount: null,
            installments: [],
          },
          confirmation: {
            status: 'blocked',
            alreadyDone: false,
            reason: 'deposit_failed',
            message: 'Wartet auf Anzahlungsrechnung',
            retryable: false,
          },
          declineDrafts: {
            status: 'failed',
            alreadyDone: false,
            reason: 'error',
            message: 'Entwurf fehlgeschlagen',
            retryable: true,
            created: 0,
            existing: 0,
            drafts: [],
          },
        },
      },
      canBook: true,
      showProjectLink: false,
    })
    app.use(i18n)
    app.mount(container)
    await nextTick()

    expect(container.querySelector('[data-result-step="deposit"]')?.getAttribute('data-status')).toBe('failed')
    expect(container.querySelector('[data-result-step="declineDrafts"]')?.getAttribute('data-status')).toBe('failed')
    const retryBtn = container.querySelector<HTMLButtonElement>('button[data-action="retry"]')
    expect(retryBtn).not.toBeNull()

    retryBtn?.click()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await nextTick()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/anfragen/case-1/buchen')
    expect(container.querySelector('[data-result-step="deposit"]')?.getAttribute('data-status')).toBe('done')
    expect(container.querySelector('button[data-action="retry"]')).toBeNull()
  })
})
