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
const button = (label: string) => [...dialog()!.querySelectorAll('button')].find((el) => el.textContent?.trim() === label)!
const description = () => document.getElementById(dialog()!.getAttribute('aria-describedby')!)!.textContent

it('opens on click without sending, naming recipient, amount and consequence', async () => {
  await open()

  expect(post).not.toHaveBeenCalled()
  expect(dialog()!.textContent).toContain('Anzahlung')
  expect(description()).toContain('Marie Fuhrmann')
  expect(description()).toContain('295,00')
  expect(description()).toContain(de.payments.issueConsequence)
  expect(dialog()!.contains(document.activeElement)).toBe(true)
})

it('sends exactly once on confirm, even when pressed twice', async () => {
  respond.with = (_form, options) => options.onSuccess?.()
  await open()
  const confirm = button(de.payments.issueInvoice)

  confirm.click()
  confirm.click()
  await settle()

  expect(post).toHaveBeenCalledTimes(1)
  expect(post).toHaveBeenCalledWith('/raten/r-2/rechnung')
  expect(dialog()).toBeNull()
})

it.each([
  ['Abbrechen', () => button(de.common.cancel).click()],
  ['X', () => button(de.common.close).click()],
  ['Escape', () => document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))],
])('sends nothing on %s and returns focus to the trigger', async (_name, close) => {
  const trigger = await open()

  close()
  await settle()

  expect(dialog()).toBeNull()
  expect(post).not.toHaveBeenCalled()
  expect(document.activeElement).toBe(trigger)
})

it('keeps the server error in the open dialog', async () => {
  respond.with = (form) => {
    form.errors = { invoice: 'Steuernummer fehlt' }
    form.processing = false
  }
  await open()

  button(de.payments.issueInvoice).click()
  await settle()

  expect(dialog()!.querySelector('[role="alert"]')!.textContent).toBe('Steuernummer fehlt')
  expect(button(de.payments.issueInvoice).disabled).toBe(false)
})

it.each([
  [[{ ...primary, name: '[gelöscht]', erased: true }], de.payments.issueRecipientErased],
  [[{ ...primary, role: 'partner' }], de.payments.issueNoRecipient],
])('names a missing recipient instead of inventing one', async (people, text) => {
  await open(people)

  expect(description()).toContain(text)
  expect(description()).not.toContain('Marie Fuhrmann')
})

it.each([
  [[{ ...primary, name: '[gelöscht]', erased: true }]],
  [[{ ...primary, role: 'partner' }]],
  [[]],
])('refuses to issue without a usable primary and links to where one is set', async (people) => {
  await open(people)

  button(de.payments.issueInvoice).click()
  await settle()

  expect(button(de.payments.issueInvoice).disabled).toBe(true)
  expect(post).not.toHaveBeenCalled()
  expect(dialog()!.querySelector('a')!.getAttribute('href')).toBe('/auftraege/p-7#kunde')
  expect(description()).not.toContain(de.payments.issueConsequence)
})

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
