// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import InstallmentInvoiceDialog from './InstallmentInvoiceDialog.vue'

type Form = { processing: boolean; errors: Record<string, string> }

const post = vi.hoisted(() => vi.fn())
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
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
  respond.with = () => {}
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

const primary = { name: 'Marie Fuhrmann', role: 'primary', erased: false }

async function open(people = [primary], rate: { unclear?: boolean; deviation?: App.Payments.Data.PaymentInstallmentData['deviation'] } = {}) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(InstallmentInvoiceDialog, { installment: { id: 'r-2', label: 'Anzahlung', amount: 29_500, ...rate }, projectId: 'p-7', people }, () => h('button', { type: 'button' }, 'Rechnung stellen')),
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
})

it('names the difference to the quote before the Schlussrechnung is issued', async () => {
  await open([primary], { deviation: { quote: 'AN-2026-1', billed: 129_000, gross: 119_000, difference: 10_000, invoiceId: null } })

  expect(description()).toContain('AN-2026-1')
  expect(description()).toContain('1.290,00')
  expect(description()).toContain('1.190,00')
})
