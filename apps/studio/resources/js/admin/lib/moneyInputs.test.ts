// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import CreditNoteImportDialog from '@/admin/components/payments/CreditNoteImportDialog.vue'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import QuoteTermsCard from '@/admin/components/quote/QuoteTermsCard.vue'
import QuoteTimeCard from '@/admin/components/quote/QuoteTimeCard.vue'
import type { SliderDraft } from '@/admin/components/quote/quotePayload'
import QuotePositionRow from '@/admin/components/quote/QuotePositionRow.vue'
import DiscountInput from '@/admin/components/quote/DiscountInput.vue'
import QuoteWorkspace from '@/admin/components/quote/QuoteWorkspace.vue'
import InvoicesImport from '@/admin/pages/Invoices/Import.vue'

const sent = vi.hoisted(() => ({ calls: [] as { method: string; url: string; data: unknown }[] }))

vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
vi.stubGlobal('fetch', () => new Promise(() => {}))

vi.mock('@inertiajs/vue3', async () => {
  const stub = await import('../../../../.storybook/inertia')
  const { computed, reactive: makeReactive } = await import('vue')

  return {
    ...stub,
    router: {
      ...stub.router,
      patch: (url: string, data: unknown) => {
        sent.calls.push({ method: 'patch', url, data })
      },
      post: (url: string, data: unknown) => {
        sent.calls.push({ method: 'post', url, data })
      },
    },
    useForm: <T extends Record<string, unknown>>(initialData: T) => {
      const initial = JSON.parse(JSON.stringify(initialData)) as T
      let transformer: ((data: T) => unknown) | null = null

      const form: Record<string, unknown> = makeReactive({
        ...initialData,
        errors: {} as Record<string, string>,
        processing: false,
        isDirty: false,
        hasErrors: computed((): boolean => Object.keys(form.errors as Record<string, string>).length > 0),
        transform: (fn: (data: T) => unknown) => {
          transformer = fn
          return form
        },
        reset: () => Object.assign(form, JSON.parse(JSON.stringify(initial))),
        clearErrors: (...keys: string[]) => {
          if (keys.length === 0) {
            form.errors = {}
            return
          }
          const next = { ...(form.errors as Record<string, string>) }
          for (const key of keys) delete next[key]
          form.errors = next
        },
        setError: (key: string, message: string) => {
          form.errors = { ...(form.errors as Record<string, string>), [key]: message }
        },
        post: (url: string) => {
          const raw = Object.fromEntries(Object.keys(initial).map((k) => [k, form[k]])) as T
          const data = transformer ? transformer(raw) : raw
          transformer = null
          sent.calls.push({ method: 'post', url, data })
        },
        patch: (url: string) => {
          const raw = Object.fromEntries(Object.keys(initial).map((k) => [k, form[k]])) as T
          const data = transformer ? transformer(raw) : raw
          transformer = null
          sent.calls.push({ method: 'patch', url, data })
        },
        put: (url: string) => {
          const raw = Object.fromEntries(Object.keys(initial).map((k) => [k, form[k]])) as T
          const data = transformer ? transformer(raw) : raw
          transformer = null
          sent.calls.push({ method: 'put', url, data })
        },
        defaults: () => form,
      })

      return Object.assign(form, {
        data: () => Object.fromEntries(Object.keys(initial).map((k) => [k, form[k]])),
      })
    },
  }
})

const i18n = () => createI18n({ legacy: false, locale: 'de', messages: { de } })

async function settle() {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
  await nextTick()
}

function setInput(input: HTMLInputElement, value: string) {
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  input.dispatchEvent(new Event('change', { bubbles: true }))
}

beforeEach(() => {
  sent.calls.length = 0
})

afterEach(() => {
  document.body.innerHTML = ''
})

describe('CreditNoteImportDialog money parsing', () => {
  async function mountCreditNote() {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(CreditNoteImportDialog, {
        open: true,
        invoiceId: 'inv-1',
        creditNote: { id: 'cn-1', number: 'GS-1', issuedOn: '2026-09-01', amount: 10_000, reason: null, fileName: 'gs.pdf' } as never,
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()
    return app
  }

  it.each([
    ['1.500', 150_000],
    ['1.500,00', 150_000],
    ['1500,5', 150_050],
    ['1500.50', 150_050],
  ])('accepts %s without blocking pattern and sends %i cents', async (entered, expected) => {
    const app = await mountCreditNote()
    const amountInput = document.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    expect(amountInput.getAttribute('pattern')).toBeNull()

    setInput(amountInput, entered)
    await settle()
    document.querySelector<HTMLFormElement>('#credit-note-import-form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(1)
    expect((sent.calls[0].data as { amount: number }).amount).toBe(expected)
    app.unmount()
  })

  it.each(['1,500', 'abc', '1.50.0'])('blocks submit and shows German error for %s', async (entered) => {
    const app = await mountCreditNote()
    const amountInput = document.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    setInput(amountInput, entered)
    await settle()

    document.querySelector<HTMLFormElement>('#credit-note-import-form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(0)
    expect(document.body.textContent).toContain(de.common.invalid.amount)
    app.unmount()
  })
})

describe('InstallmentPaidDialog money parsing', () => {
  async function mountPaidDialog() {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        open: true,
        bare: true,
        installmentId: 'inst-1',
        subject: 'Anzahlung',
        remaining: 150_000,
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()
    return app
  }

  it('parses German thousands notation and blocks invalid input', async () => {
    const app = await mountPaidDialog()
    const amountInput = document.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!

    setInput(amountInput, '12abc')
    await settle()
    document.querySelector<HTMLFormElement>('#installment-paid-form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(0)
    expect(document.body.textContent).toContain(de.common.invalid.amount)

    setInput(amountInput, '1.500,50')
    await settle()
    document.querySelector<HTMLFormElement>('#installment-paid-form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(1)
    expect((sent.calls[0].data as { amount: number }).amount).toBe(150_050)
    app.unmount()
  })
})

describe('QuoteTermsCard, QuoteTimeCard, QuotePositionRow and DiscountInput', () => {
  it('shows inline error for invalid installment minimum and never drops errors', async () => {
    const stages = ref([{ percent: 30, label: 'Anzahlung', minimum: '1,500', note: '', dueOn: '', fixed: false }])
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(QuoteTermsCard, {
        stages: stages.value,
        'onUpdate:stages': (v: typeof stages.value) => (stages.value = v),
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()

    expect(root.querySelector('[role="alert"]')?.textContent).toContain(de.common.invalid.amount)

    stages.value[0].minimum = '1.500,00'
    await settle()
    expect(root.querySelector('[role="alert"]')).toBeNull()
    app.unmount()
  })

  it('catches NaN hourlyRate in QuoteTimeCard instead of passing NaN <= 0', async () => {
    const slider = ref<SliderDraft>({ hourlyRate: 'abc', minHours: 2, maxHours: 8, imagesPerHour: 50, hours: 4, stages: [] })
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(QuoteTimeCard, {
        timeTitle: 'Reportage',
        timeDescription: '',
        slider: slider.value,
        'onUpdate:timeTitle': () => {},
        'onUpdate:timeDescription': () => {},
        'onUpdate:slider': (v: typeof slider.value) => (slider.value = v),
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()

    expect(root.querySelector('[role="alert"]')?.textContent).toContain(de.common.invalid.amount)
    app.unmount()
  })

  it('handles negative deductions and rejects invalid unitPrice without rendering NaN €', async () => {
    const row = reactive({
      title: 'Abzug',
      description: '',
      quantity: 1,
      unitPrice: '-1.500,50',
      discount: '',
      vatRate: null,
      taxCategory: 'standard' as const,
      selectable: false,
      selected: false,
      outcome: '',
      hasImage: false,
    })
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(QuotePositionRow, {
        mode: 'classic',
        quoteId: 'q-1',
        canManageCatalog: false,
        row,
        amount: -150_050,
        vatMode: 'standard',
        open: true,
        'onUpdate:open': () => {},
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()

    expect(root.textContent).toContain('1.500,50')
    expect(root.textContent).not.toContain('NaN')

    row.unitPrice = '1,500'
    await settle()

    expect(root.textContent).not.toContain('NaN')
    expect(root.querySelector('[role="alert"]')?.textContent).toContain(de.common.invalid.amount)
    app.unmount()
  })

  it('shows error on invalid DiscountInput instead of silently dropping it', async () => {
    const model = ref('abc')
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(DiscountInput, {
        modelValue: model.value,
        'onUpdate:modelValue': (v: string) => (model.value = v),
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()

    expect(root.querySelector('[role="alert"]')?.textContent).toContain(de.common.invalid.discount)
    app.unmount()
  })
})

describe('QuoteWorkspace planForm total error and Invoices/Import NaN guard', () => {
  it('renders planForm.errors.total and blocks submit on invalid plan total', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(QuoteWorkspace, {
        projectId: 'p-1',
        canManageQuotes: false,
        canManagePaymentPlan: true,
        quotes: [],
        packages: [],
        catalogItems: [],
        contacts: [],
        canManageCatalog: false,
        paymentPlan: null,
        vatSettings: { mode: 'standard', rate: 1900, note: null },
      }),
    })
    app.use(i18n())
    app.mount(root)
    await settle()

    const totalInput = root.querySelector<HTMLInputElement>('#plan-total')!
    setInput(totalInput, '1,500')
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(0)
    expect(root.querySelector('[role="alert"]')?.textContent).toContain(de.common.invalid.amount)

    setInput(totalInput, '1.500,00')
    await settle()
    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(1)
    expect((sent.calls[0].data as { total: number }).total).toBe(150_000)
    app.unmount()
    vi.unstubAllGlobals()
  })

  it('does not write NaN into VAT when gross is invalid in Invoices/Import', async () => {
    // The VAT default is the server's answer to the gross that was typed.
    const vatByGross: Record<number, number> = { 119_000: 19_000, 150_000: 23_950 }
    vi.stubGlobal('fetch', async (_url: string, init?: RequestInit) => {
      if (!init?.body) return { ok: true, json: async () => [] }
      const body = JSON.parse(String(init.body))

      return { ok: true, json: async () => ({ figures: { gross: 0 }, grossVat: vatByGross[body.paper_gross] ?? null }) }
    })
    const answered = () => new Promise((resolve) => setTimeout(resolve, 200))

    const stub = await import('../../../../.storybook/inertia')
    stub.setPage({})

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp(InvoicesImport, {
      invoice: {
        id: 'inv-1',
        number: 'RE-1',
        issuedOn: '2026-09-01',
        dueOn: null,
        mode: 'total',
        total: 119_000,
        rate: 1900,
        vat: 19_000,
        discountType: null,
        discountValue: null,
        items: [],
        payments: [{ amount: 119_000, paidOn: '2026-09-02' }],
        fileName: 're.pdf',
      },
      project: null,
      contact: { id: 'c-1', name: 'Lena Brandt', email: null, phone: null, projectCount: 1 },
    } as never)
    app.config.globalProperties.$page = stub.usePage() as never
    app.use(i18n())
    app.mount(root)
    await settle()

    const decimals = [...root.querySelectorAll<HTMLInputElement>('input[inputmode="decimal"]')]
    expect(decimals.every((el) => el.getAttribute('pattern') === null)).toBe(true)

    const [grossInput, vatInput] = decimals
    setInput(grossInput, 'abc')
    await settle()

    expect(vatInput.value).not.toContain('NaN')

    root.querySelector<HTMLFormElement>('#invoice-import')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(0)
    expect(root.textContent).toContain(de.common.invalid.amount)

    setInput(grossInput, '1.500')
    await answered()
    await settle()
    expect(vatInput.value).toBe('239.50')

    root.querySelector<HTMLFormElement>('#invoice-import')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(sent.calls).toHaveLength(1)
    expect((sent.calls[0].data as { total: number }).total).toBe(150_000)
    app.unmount()
  })
})
