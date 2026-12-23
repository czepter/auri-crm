// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import { setPage } from '../../../../../.storybook/inertia'
import de from '@/locales/de.json'
import InstallmentStornoDialog from './InstallmentStornoDialog.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return { ...inertia, useForm: (data: Record<string, unknown>) => Object.assign(inertia.useForm(data), { post }) }
})

afterEach(() => {
  document.body.innerHTML = ''
  setPage({})
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

async function open() {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({ render: () => h(InstallmentStornoDialog, { invoiceId: 'in-5', number: 'RE-2026-5', recipient: 'Marie Fuhrmann', amount: 29_500 }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  const trigger = root.querySelector('button')!
  trigger.click()
  await settle()
  return trigger
}

const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')
const button = (label: string) => [...dialog()!.querySelectorAll('button')].find((el) => el.textContent?.trim() === label)!

it('names number, amount and consequence', async () => {
  await open()

  expect(dialog()!.textContent).toContain('RE-2026-5')
  const description = document.getElementById(dialog()!.getAttribute('aria-describedby')!)!.textContent
  expect(description).toContain('295,00')
  expect(description).toContain(de.payments.stornoConsequence)
})

it('keeps submit disabled without a kind', async () => {
  await open()

  expect(button(de.payments.stornoSubmit).disabled).toBe(true)
})

it('sends nothing on cancel and forgets input and errors', async () => {
  setPage({ errors: { reason: 'Grund fehlt' } })
  const trigger = await open()
  const reason = dialog()!.querySelector('textarea')!
  reason.value = 'Doppelt'
  reason.dispatchEvent(new Event('input'))
  await settle()
  expect(dialog()!.textContent).toContain('Grund fehlt')

  button(de.common.cancel).click()
  await settle()

  expect(dialog()).toBeNull()
  expect(post).not.toHaveBeenCalled()

  trigger.click()
  await settle()

  expect(dialog()!.querySelector('textarea')!.value).toBe('')
  expect(dialog()!.textContent).not.toContain('Grund fehlt')
})
