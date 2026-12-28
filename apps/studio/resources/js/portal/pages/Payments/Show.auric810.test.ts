// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Show from './Show.vue'
import Invoice from './Invoice.vue'

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  inertia.setPage({
    brand: 'Studio Nordlicht',
    contact: { name: 'Lena Meier' },
    portal: { brand: 'Studio Nordlicht' },
  }, '/projekte/p-1/zahlungen')

  return { ...inertia }
})

afterEach(() => {
  document.body.innerHTML = ''
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

function mountComponent(component: unknown, props: Record<string, unknown>) {
  const host = document.createElement('div')
  document.body.appendChild(host)
  const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
  const app = createApp({ render: () => h(component as never, props) })
  app.use(i18n)
  app.mount(host)

  return { host, unmount: () => app.unmount() }
}

describe('AURIC-810 portal payment visibility', () => {
  it('shows Stripe pay button only when stripePayable is true and falls back to bank transfer after partial manual payment', async () => {
    const { host, unmount } = mountComponent(Show, {
      contact: { name: 'Lena Meier' },
      showSwitcher: false,
      project: { id: 'p-1', name: 'Hochzeit Meier' },
      plan: {
        id: 'pl-1',
        total: 100_000,
        openTotal: 80_000,
        paidTotal: 20_000,
        reference: 'RE-2026-001',
        installments: [
          {
            id: 'ra-partial',
            amount: 50_000,
            remaining: 30_000,
            paidAmount: 20_000,
            payableOn: '2026-08-22',
            status: 'partial',
            portalState: 'open',
            cancelledOn: null,
            statusLabel: 'Teilzahlung',
            label: 'Anzahlung',
            invoiceId: 'inv-1',
            invoiceNumber: 'RE-2026-001',
            hasInvoiceDocument: true,
            creditNotes: [],
            stripePayable: false,
          },
          {
            id: 'ra-full',
            amount: 50_000,
            remaining: 50_000,
            paidAmount: 0,
            payableOn: '2026-08-25',
            status: 'invoiced',
            portalState: 'open',
            cancelledOn: null,
            statusLabel: 'Gestellt',
            label: 'Restbetrag',
            invoiceId: 'inv-2',
            invoiceNumber: 'RE-2026-002',
            hasInvoiceDocument: true,
            creditNotes: [],
            stripePayable: true,
          },
        ],
      },
      payableIds: ['ra-partial', 'ra-full'],
      quote: { number: 'AN-2026-001' },
      stripeEnabled: true,
      paymentStatus: null,
      bankDetails: {
        accountHolder: 'Studio Nordlicht',
        iban: 'DE89370400440532013000',
        bic: 'COBADEFFXXX',
      },
    })

    await settle()

    const payButtons = Array.from(host.querySelectorAll('button')).filter(
      (btn) => btn.textContent?.includes(de.portal.payButton),
    )

    // Only the unpaid full invoice (ra-full) gets the Stripe button; the partially paid invoice must NOT show a Stripe button.
    expect(payButtons).toHaveLength(1)
    expect(payButtons[0].textContent?.trim()).toBe(de.portal.payButton)
    expect(host.textContent).toContain('RE-2026-001')
    expect(host.textContent).toContain('DE89 3704 0044 0532 0130 00')

    unmount()
  })

  it('hides the Stripe button on Portal Invoice view when payInstallmentId is null while keeping PDF figures visible', async () => {
    const { host, unmount } = mountComponent(Invoice, {
      contact: { name: 'Lena Meier' },
      showSwitcher: false,
      project: { id: 'p-1', name: 'Hochzeit Meier' },
      invoice: {
        id: 'inv-1',
        number: 'RE-2026-001',
        status: 'partial',
        statusLabel: 'Teilzahlung',
        hasDocument: true,
        metaRows: [['Rechnungsnummer', 'RE-2026-001']],
        lines: [],
        deposits: [],
        summaryRows: [['Netto', '420,17 €'], ['Umsatzsteuer 19 %', '79,83 €'], ['Gesamtbetrag', '500,00 €']],
        vatNote: '',
        paymentLines: ['Zahlbar bis 22.08.2026 ohne Abzug.', 'IBAN DE89370400440532013000'],
        intro: '',
        outro: '',
        description: 'Anzahlung',
        creditNotes: [],
      },
      payInstallmentId: null,
    })

    await settle()

    const payButtons = Array.from(host.querySelectorAll('button')).filter(
      (btn) => btn.textContent?.includes(de.portal.payButton),
    )

    expect(payButtons).toHaveLength(0)
    expect(host.textContent).toContain('500,00 €')
    expect(host.textContent).toContain('Teilzahlung')

    unmount()
  })

  it('M-B: shows "Zahlung wird verarbeitet" and hides pay actions on Show and Invoice while Stripe payment is processing', async () => {
    const { host: showHost, unmount: unmountShow } = mountComponent(Show, {
      contact: { name: 'Lena Meier' },
      showSwitcher: false,
      project: { id: 'p-1', name: 'Hochzeit Meier' },
      plan: {
        id: 'pl-1',
        total: 50_000,
        openTotal: 50_000,
        paidTotal: 0,
        reference: 'RE-2026-001',
        installments: [
          {
            id: 'ra-proc',
            amount: 50_000,
            remaining: 50_000,
            paidAmount: 0,
            payableOn: '2026-08-22',
            status: 'invoiced',
            portalState: 'open',
            cancelledOn: null,
            statusLabel: 'Gestellt',
            label: 'Anzahlung',
            invoiceId: 'inv-1',
            invoiceNumber: 'RE-2026-001',
            hasInvoiceDocument: true,
            creditNotes: [],
            stripePayable: false,
            stripeProcessing: true,
          },
        ],
      },
      payableIds: [],
      quote: { number: 'AN-2026-001' },
      stripeEnabled: true,
      paymentStatus: 'processing',
      bankDetails: {
        accountHolder: 'Studio Nordlicht',
        iban: 'DE89370400440532013000',
        bic: 'COBADEFFXXX',
      },
    })

    await settle()

    const showPayButtons = Array.from(showHost.querySelectorAll('button')).filter(
      (btn) => btn.textContent?.includes(de.portal.payButton),
    )

    expect(showPayButtons).toHaveLength(0)
    expect(showHost.textContent).toContain('Zahlung wird verarbeitet')
    expect(showHost.textContent).not.toContain('Zahlung eingegangen.')

    unmountShow()

    const { host: invoiceHost, unmount: unmountInvoice } = mountComponent(Invoice, {
      contact: { name: 'Lena Meier' },
      showSwitcher: false,
      project: { id: 'p-1', name: 'Hochzeit Meier' },
      invoice: {
        id: 'inv-1',
        number: 'RE-2026-001',
        status: 'open',
        statusLabel: 'Offen',
        hasDocument: true,
        metaRows: [['Rechnungsnummer', 'RE-2026-001']],
        lines: [],
        deposits: [],
        summaryRows: [['Netto', '420,17 €'], ['Umsatzsteuer 19 %', '79,83 €'], ['Gesamtbetrag', '500,00 €']],
        vatNote: '',
        paymentLines: ['Zahlbar bis 22.08.2026 ohne Abzug.', 'IBAN DE89370400440532013000'],
        intro: '',
        outro: '',
        description: 'Anzahlung',
        creditNotes: [],
      },
      payInstallmentId: null,
      paymentProcessing: true,
    })

    await settle()

    const invoicePayButtons = Array.from(invoiceHost.querySelectorAll('button')).filter(
      (btn) => btn.textContent?.includes(de.portal.payButton),
    )

    expect(invoicePayButtons).toHaveLength(0)
    expect(invoiceHost.textContent).toContain('Zahlung wird verarbeitet')

    unmountInvoice()
  })
})
