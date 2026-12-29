// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import InstallmentInvoiceDialog from './InstallmentInvoiceDialog.vue'

type Form = { processing: boolean; errors: Record<string, string> }

const post = vi.hoisted(() => vi.fn())
const patch = vi.hoisted(() => vi.fn())
const respond = vi.hoisted(() => ({ with: (_form: Form, _options: { onSuccess?: () => void }) => {} }))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data)
      return Object.assign(form, {
        post: (url: string, options: { onSuccess?: () => void }) => {
          post(url)
          form.processing = true
          respond.with(form, options)
        },
        patch: (url: string, options: { onSuccess?: () => void }) => {
          patch(url)
          form.processing = true
          respond.with(form, options)
        },
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
  patch.mockClear()
  respond.with = () => {}
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

const primary = { name: 'Marie Fuhrmann', role: 'primary', erased: false }

async function open(
  people = [primary],
  rate: {
    invoiceId?: string | null
    unclear?: boolean
    deviation?: App.Payments.Data.PaymentInstallmentData['deviation']
    doubleBilling?: App.Payments.Data.PaymentInstallmentData['doubleBilling']
  } = {},
  acceptedQuotes?: { id: string; number: string | null; gross: number }[],
) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(
      InstallmentInvoiceDialog,
      { installment: { id: 'r-2', label: 'Anzahlung', amount: 29_500, ...rate }, projectId: 'p-7', people, acceptedQuotes },
      () => h('button', { type: 'button' }, 'Rechnung stellen'),
    ),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  const trigger = root.querySelector('button')!
  trigger.focus()
  trigger.click()
  await settle()
  return trigger
}

const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')
const description = () => document.getElementById(dialog()!.getAttribute('aria-describedby')!)!.textContent

it.each([true, false])('warns before issuing a rate without a clear quote: %s', async (unclear) => {
  await open([primary], { unclear })

  expect(description().includes(de.payments.issueUnclearQuote)).toBe(unclear)
  const issueButton = [...dialog()!.querySelectorAll('button')].find((button) => button.textContent?.includes(de.payments.issueInvoice))!
  expect(issueButton.disabled).toBe(unclear)
})

it('names the difference to the quote before the Schlussrechnung is issued', async () => {
  await open([primary], { deviation: { quote: 'AN-2026-1', billed: 129_000, gross: 119_000, difference: 10_000, invoiceId: null } })

  expect(description()).toContain('AN-2026-1')
  expect(description()).toContain('1.290,00')
  expect(description()).toContain('1.190,00')
})

it('shows non-blocking double-billing warning with quote number, billed and excess amounts', async () => {
  await open([primary], { doubleBilling: { quote: 'AN-2026-9', billed: 59_500, gross: 119_000, excess: 59_500 } })

  expect(description()).toContain('AN-2026-9')
  expect(description()).toContain('595,00')
  const issueButton = [...dialog()!.querySelectorAll('button')].find((button) => button.textContent?.includes(de.payments.issueInvoice))!
  expect(issueButton.disabled).toBe(false)
})

it('lets staff assign an accepted quote on an unclear rate before issuing', async () => {
  await open([primary], { unclear: true }, [
    { id: 'q-1', number: 'AN-2026-1', gross: 119_000 },
    { id: 'q-2', number: 'AN-2026-2', gross: 53_500 },
  ])

  const radios = dialog()!.querySelectorAll<HTMLButtonElement>('[role="radio"]')
  expect(radios).toHaveLength(2)
  radios[0]!.click()
  await settle()

  const assignButton = [...dialog()!.querySelectorAll('button')].find((button) => button.textContent?.includes(de.payments.assignQuote))!
  expect(assignButton.disabled).toBe(false)
  assignButton.click()
  await settle()

  expect(patch).toHaveBeenCalledWith('/raten/r-2/angebot')
})

it('opens in assign-only mode for an already-invoiced unclear rate without showing an issue button', async () => {
  await open([primary], { invoiceId: 'inv-1', unclear: true }, [
    { id: 'q-1', number: 'AN-2026-1', gross: 119_000 },
    { id: 'q-2', number: 'AN-2026-2', gross: 53_500 },
  ])

  const buttons = [...dialog()!.querySelectorAll('button')]
  expect(buttons.some((button) => button.textContent?.includes(de.payments.issueInvoice))).toBe(false)

  const radios = dialog()!.querySelectorAll<HTMLButtonElement>('[role="radio"]')
  radios[0]!.click()
  await settle()

  const assignButton = buttons.find((button) => button.textContent?.includes(de.payments.assignQuote))!
  assignButton.click()
  await settle()

  expect(patch).toHaveBeenCalledWith('/raten/r-2/angebot')
  expect(post).not.toHaveBeenCalled()
})
