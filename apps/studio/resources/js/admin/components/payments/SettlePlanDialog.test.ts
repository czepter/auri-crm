// @vitest-environment happy-dom
import { createApp, defineComponent, h, inject, nextTick, provide } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import CaseRail from '@/admin/components/crm/CaseRail.vue'
import SettlePlanDialog from './SettlePlanDialog.vue'

vi.mock('@/ui/select', () => ({
  Select: defineComponent({
    props: { modelValue: { type: String, default: '' } },
    emits: ['update:modelValue'],
    setup(props, { emit, slots }) {
      provide('settleSelect', (value: string) => emit('update:modelValue', value))
      return () => h('div', { 'data-select': '', 'data-value': props.modelValue }, slots.default?.())
    },
  }),
  SelectTrigger: { template: '<button type="button" role="combobox"><slot /></button>' },
  SelectValue: { template: '<span />' },
  SelectContent: { template: '<div data-select-content><slot /></div>' },
  SelectItem: defineComponent({
    props: { value: { type: String, required: true } },
    setup(props, { slots }) {
      const choose = inject<(value: string) => void>('settleSelect')
      return () => h('button', {
        type: 'button',
        role: 'option',
        'data-option': props.value,
        onClick: () => choose?.(props.value),
      }, slots.default?.())
    },
  }),
}))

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
    serviceDate: null,
    ...overrides,
  }
}

function makePlan(
  installments: TestInstallment[],
  extra: Record<string, unknown> = {},
): App.Payments.Data.PaymentPlanData {
  return {
    id: 'plan-1',
    total: installments.reduce((sum, row) => sum + row.amount, 0),
    openTotal: installments.reduce((sum, row) => sum + row.remaining, 0),
    paidTotal: 0,
    paidShare: 0,
    reference: null,
    settledOn: null,
    installments: installments as App.Payments.Data.PaymentInstallmentData[],
    hints: [],
    offers: [],
    takesNewRates: false,
    waivableQuotes: [],
    acceptedQuotes: [],
    ...extra,
  }
}

async function openSettleDialog(installments: TestInstallment[], extra: Record<string, unknown> = {}) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(SettlePlanDialog, { plan: makePlan(installments, extra) }) })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  await settle()

  root.querySelector<HTMLButtonElement>('button')!.click()
  await settle()

  return { app, root, dialog: document.querySelector<HTMLElement>('[role="dialog"]')! }
}

describe('SettlePlanDialog & CaseRail credited status handling', () => {
  it('offers keep/credit with unpaid void note and Stripe skip confirmation for open partial rates', async () => {
    const openPartial = installment({
      id: 'ra-partial-open',
      label: 'Anzahlung',
      amount: 50_000,
      paidAmount: 20_000,
      remaining: 30_000,
      settledVia: 'stripe',
      settledViaLabel: 'Stripe',
      status: 'partial',
      statusLabel: 'Teilzahlung',
      invoiceStatus: 'partial',
      invoiceStatusLabel: 'Teilzahlung',
      settleCreditable: 20_000,
    })

    const { app, dialog } = await openSettleDialog([openPartial])

    expect(dialog.querySelectorAll('[role="combobox"]')).toHaveLength(1)
    expect(dialog.textContent).toContain('300,00')

    // Switch to credit, change refund to 120 €, check "Ohne Stripe-Erstattung", confirm AlertDialog
    dialog.querySelector<HTMLElement>('[data-option="credit"]')!.click()
    await settle()

    const amountInput = dialog.querySelector<HTMLInputElement>('input')!
    expect(amountInput.value).toBe('200.00')
    amountInput.value = '120.00'
    amountInput.dispatchEvent(new Event('input'))
    await settle()

    const skipBtn = dialog.querySelector<HTMLButtonElement>('button[role="checkbox"]')!
    skipBtn.click()
    await settle()
    expect(dialog.textContent).toContain('Der Kunde bekommt über Auri kein Geld zurück')

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()
    expect(post).not.toHaveBeenCalled()

    const alertDialog = document.querySelector<HTMLElement>('[role="alertdialog"]')!
    const confirmBtn = [...alertDialog.querySelectorAll('button')].find((b) => b.textContent?.includes('Ohne Stripe-Erstattung erstellen'))!
    confirmBtn.click()
    await settle()

    expect(post).toHaveBeenCalledWith('/zahlungsplaene/plan-1/abwickeln', {
      decisions: {
        'ra-partial-open': { action: 'credit', amount: 12_000, without_stripe_refund: true },
      },
    })
    app.unmount()
  })

  it('Fund 5 / Greta A: announces waiving (not voiding) the open share on an uninvoiced partial rate', async () => {
    const uninvoicedPartial = installment({
      id: 'ra-partial-uninvoiced',
      label: 'Anzahlung',
      amount: 50_000,
      paidAmount: 20_000,
      remaining: 30_000,
      status: 'partial',
      statusLabel: 'Teilzahlung',
      invoiceId: null,
      invoiceNumber: null,
      invoicedOn: null,
      hasInvoiceDocument: false,
      invoiceStatus: null,
      invoiceStatusLabel: null,
      settleCreditable: 0,
    })

    const { app, dialog } = await openSettleDialog([uninvoicedPartial])

    expect(dialog.querySelectorAll('[role="combobox"]')).toHaveLength(0)
    expect(dialog.textContent).toContain('300,00')
    expect(dialog.textContent).toContain('gestrichen')
    expect(dialog.textContent).not.toContain('wird storniert')
    app.unmount()
  })

  it('Fund 1: shows server-reported open free positions that stay open outside the plan', async () => {
    const partialRate = installment({
      id: 'ra-partial-free',
      label: 'Anzahlung',
      amount: 50_000,
      paidAmount: 20_000,
      remaining: 30_000,
      status: 'partial',
      statusLabel: 'Teilzahlung',
      invoiceNumber: 'RE-2026-42',
      settleCreditable: 20_000,
    })

    const { app, dialog } = await openSettleDialog([partialRate], {
      openFreeInvoices: [{ invoiceNumber: 'RE-2026-42', amount: 11_900 }],
    })

    expect(dialog.textContent).toContain('RE-2026-42')
    expect(dialog.textContent).toContain('119,00')
    expect(dialog.textContent).toContain('bleibt offen')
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
    const creditOption = dialog.querySelector<HTMLElement>('[data-option="credit"]')
    expect(creditOption).toBeTruthy()
    creditOption!.click()
    await settle()

    const amountInput = dialog.querySelector<HTMLInputElement>('input')!
    expect(amountInput.value).toBe('100.00')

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
