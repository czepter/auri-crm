// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import CaseRail from '@/admin/components/crm/CaseRail.vue'
import SettlePlanDialog from './SettlePlanDialog.vue'

type PostOptions = { onSuccess?: () => void }

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      let transformFn: ((d: Record<string, unknown>) => Record<string, unknown>) | null = null
      const form = inertia.useForm(data)
      const wrapped = Object.assign(form, {
        transform: (fn: (d: Record<string, unknown>) => Record<string, unknown>) => {
          transformFn = fn
          return wrapped
        },
        post: (url: string, options: PostOptions = {}) => {
          const payload = transformFn ? transformFn(form.data()) : form.data()
          post(url, payload)
          options.onSuccess?.()
        },
      })
      return wrapped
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
}

type TestInstallment = App.Payments.Data.PaymentInstallmentData & { settleCreditable?: number }

function installment(overrides: Partial<TestInstallment> = {}): TestInstallment {
  return {
    id: 'ra-1',
    amount: 20_000,
    dueOn: '2026-12-01',
    payableOn: '2026-12-01',
    status: 'credited',
    statusLabel: 'Gutgeschrieben',
    sortOrder: 0,
    label: 'Anzahlung',
    settledVia: 'transfer',
    settledViaLabel: 'Überweisung',
    paidOn: '2026-12-10',
    paymentReference: 'REF-1',
    paidAmount: 15_000,
    remaining: 0,
    isLate: false,
    cancelledOn: null,
    invoiceId: 'inv-1',
    invoiceNumber: 'RE-2026-1',
    invoicedOn: '2026-11-20',
    hasInvoiceDocument: true,
    creditNotes: [],
    invoiceStatus: 'paid',
    invoiceStatusLabel: 'Bezahlt',
    quoteNumber: null,
    unclear: false,
    deviation: null,
    doubleBilling: null,
    covered: false,
    undoable: false,
    settleCreditable: 0,
    ...overrides,
  }
}

function makePlan(installments: TestInstallment[]): App.Payments.Data.PaymentPlanData {
  return {
    id: 'plan-1',
    total: installments.reduce((sum, row) => sum + row.amount, 0),
    openTotal: installments.reduce((sum, row) => sum + row.remaining, 0),
    reference: null,
    settledOn: null,
    installments: installments as App.Payments.Data.PaymentInstallmentData[],
    hints: [],
    offers: [],
    takesNewRates: false,
    waivableQuotes: [],
    acceptedQuotes: [],
  }
}

async function openSettleDialog(installments: TestInstallment[]) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(SettlePlanDialog, { plan: makePlan(installments) }) })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  await settle()

  root.querySelector<HTMLButtonElement>('button')!.click()
  await settle()

  return { app, root, dialog: document.querySelector<HTMLElement>('[role="dialog"]')! }
}

describe('SettlePlanDialog & CaseRail credited status handling', () => {
  it('F1: keeps open partial rates non-selectable with an explicit no-credit notice in SettlePlanDialog', async () => {
    const openPartial = installment({
      id: 'ra-partial-open',
      label: 'Anzahlung',
      amount: 50_000,
      paidAmount: 20_000,
      remaining: 30_000,
      status: 'partial',
      statusLabel: 'Teilzahlung',
      invoiceStatus: 'partial',
      invoiceStatusLabel: 'Teilzahlung',
      settleCreditable: 0,
    })

    const { app, dialog } = await openSettleDialog([openPartial])

    expect(dialog.querySelectorAll('[role="combobox"]')).toHaveLength(0)
    expect(dialog.textContent).toContain(de.payments.settleKeep)
    expect(dialog.textContent).toContain('Gutschrift und Erstattung für offene Teilzahlung in Auri nicht möglich.')

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith('/zahlungsplaene/plan-1/abwickeln', {
      decisions: {},
    })
    app.unmount()
  })

  it('F2: offers keep/credit only when settleCreditable > 0, prefills settleCreditable, and labels unpaid credited rates as credited', async () => {
    const partialCredited = installment({
      id: 'ra-partial',
      label: 'Anzahlung',
      amount: 20_000,
      paidAmount: 15_000,
      status: 'credited',
      statusLabel: 'Gutgeschrieben',
      settleCreditable: 10_000,
    })
    const zeroCredited = installment({
      id: 'ra-zero-credited',
      label: '2. Rate',
      amount: 20_000,
      paidAmount: 10_000,
      status: 'credited',
      statusLabel: 'Gutgeschrieben',
      sortOrder: 1,
      settleCreditable: 0,
    })
    const zeroPaid = installment({
      id: 'ra-zero-paid',
      label: '3. Rate',
      amount: 20_000,
      paidAmount: 20_000,
      status: 'paid',
      statusLabel: 'Bezahlt',
      sortOrder: 2,
      settleCreditable: 0,
    })
    const unpaidCredited = installment({
      id: 'ra-unpaid',
      label: 'Restbetrag',
      amount: 30_000,
      paidAmount: 0,
      paidOn: null,
      settledVia: null,
      settledViaLabel: null,
      status: 'credited',
      statusLabel: 'Gutgeschrieben',
      sortOrder: 3,
      settleCreditable: 0,
    })

    const { app, dialog } = await openSettleDialog([partialCredited, zeroCredited, zeroPaid, unpaidCredited])

    const comboboxes = dialog.querySelectorAll<HTMLElement>('[role="combobox"]')
    expect(comboboxes).toHaveLength(1)
    expect(dialog.textContent).toContain('Gutgeschrieben')
    expect(dialog.textContent).not.toContain(de.payments.settleVoid)

    // Switch to 'credit' and verify the prefill equals settleCreditable (100,00 €), NOT paidAmount (150,00 €)
    comboboxes[0].click()
    await settle()
    const creditOption = Array.from(document.querySelectorAll<HTMLElement>('[role="option"]'))
      .find((el) => el.textContent?.includes(de.payments.settleCredit))
    expect(creditOption).toBeTruthy()
    creditOption!.click()
    await settle()

    const amountInput = dialog.querySelector<HTMLInputElement>('input')!
    expect(amountInput.value).toBe('100,00')

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith('/zahlungsplaene/plan-1/abwickeln', {
      decisions: {
        'ra-partial': { action: 'credit', amount: 10_000 },
      },
    })
    app.unmount()
  })

  it('shows paidOn in CaseRail for credited rates with a payment date and dueOn for unpaid credited rates', async () => {
    const partialCredited = installment({
      id: 'ra-1',
      label: 'Anzahlung',
      dueOn: '2026-12-01',
      paidOn: '2026-12-10',
      paidAmount: 15_000,
      status: 'credited',
      statusLabel: 'Gutgeschrieben',
    })
    const unpaidCredited = installment({
      id: 'ra-2',
      label: 'Restbetrag',
      dueOn: '2026-12-20',
      paidOn: null,
      settledVia: null,
      settledViaLabel: null,
      paidAmount: 0,
      status: 'credited',
      statusLabel: 'Gutgeschrieben',
      sortOrder: 1,
    })

    const header = {
      id: 'case-1',
      title: 'Testprojekt',
      people: [],
      paymentPlan: makePlan([partialCredited, unpaidCredited]),
      canManagePaymentPlan: false,
      canManageMessages: false,
      isBooked: false,
      primaryShootCancelled: false,
      galleries: [],
      voucher: null,
      recurringDates: [],
      history: [],
    } as unknown as App.Crm.Screens.CaseHeaderData

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({ render: () => h(CaseRail, { header }) })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    expect(root.textContent).toContain('10.12.2026')
    expect(root.textContent).not.toContain('01.12.2026')
    expect(root.textContent).toContain('20.12.2026')
    expect(root.textContent).not.toContain(de.payments.tickUndated)
    app.unmount()
  })
})
