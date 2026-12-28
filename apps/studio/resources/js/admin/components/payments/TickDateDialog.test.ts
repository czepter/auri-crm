// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import TickDateDialog from './TickDateDialog.vue'

type Form = {
  paid_on: string
  processing: boolean
  errors: Record<string, string>
  data: () => Record<string, unknown>
}

const patch = vi.hoisted(() => vi.fn())
const respond = vi.hoisted(() => ({ with: (_form: Form, _options: { onSuccess?: () => void }) => {} }))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data)
      return Object.assign(form, {
        patch: (url: string, options: { preserveScroll?: boolean; onSuccess?: () => void } = {}) => {
          patch(url, form.data(), { preserveScroll: options.preserveScroll })
          respond.with(form as unknown as Form, options)
        },
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  patch.mockClear()
  respond.with = () => {}
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

async function mountDialog(props: { installmentId: string; currentDate?: string | null; label?: string }) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(TickDateDialog, props),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await settle()
  return root
}

const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')

async function typeDate(input: HTMLInputElement, value: string) {
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await settle()
}

describe('TickDateDialog', () => {
  it('prefills currentDate, submits the changed date and closes on success', async () => {
    respond.with = (_form, options) => options.onSuccess?.()

    const root = await mountDialog({
      installmentId: 'ra-7',
      currentDate: '2026-08-10',
      label: de.payments.tickDateEdit,
    })

    const trigger = root.querySelector('button')!
    expect(trigger.textContent?.trim()).toBe('Datum ändern')

    trigger.click()
    await settle()

    const input = dialog()!.querySelector<HTMLInputElement>('input')!
    const submit = dialog()!.querySelector<HTMLButtonElement>('button[type="submit"]')!
    expect(input.value).toBe('10.08.2026')
    expect(submit.disabled).toBe(false)

    await typeDate(input, '05.08.2026')
    dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(patch).toHaveBeenCalledWith('/raten/ra-7/eingang', { paid_on: '2026-08-05' }, { preserveScroll: true })
    expect(dialog()).toBeNull()
  })

  it('disables submit until a valid date is entered when adding a missing date', async () => {
    const root = await mountDialog({ installmentId: 'ra-8' })
    const trigger = root.querySelector('button')!
    expect(trigger.textContent?.trim()).toBe('Datum nachtragen')

    trigger.click()
    await settle()

    const input = dialog()!.querySelector<HTMLInputElement>('input')!
    const submit = dialog()!.querySelector<HTMLButtonElement>('button[type="submit"]')!
    expect(input.value).toBe('')
    expect(submit.disabled).toBe(true)

    await typeDate(input, '14.07.2026')
    expect(submit.disabled).toBe(false)
  })

  it('keeps the dialog open and shows the server validation error on failure, clearing it on reopen', async () => {
    const message = 'Bezahlt am muss ein Datum vor oder gleich heute sein.'
    respond.with = (form) => {
      form.errors = { paid_on: message }
    }

    const root = await mountDialog({
      installmentId: 'ra-9',
      currentDate: '2026-08-10',
      label: de.payments.tickDateEdit,
    })
    const trigger = root.querySelector('button')!

    trigger.click()
    await settle()

    const input = dialog()!.querySelector<HTMLInputElement>('input')!
    await typeDate(input, '31.12.2029')
    dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(patch).toHaveBeenCalledWith('/raten/ra-9/eingang', { paid_on: '2029-12-31' }, { preserveScroll: true })
    expect(dialog()).not.toBeNull()
    expect(dialog()!.textContent).toContain(message)

    // Closing and reopening restores the saved date and clears the error.
    const cancel = [...dialog()!.querySelectorAll('button')].find((button) => button.textContent?.trim() === de.common.cancel)!
    cancel.click()
    await settle()
    expect(dialog()).toBeNull()

    trigger.click()
    await settle()
    expect(dialog()!.querySelector<HTMLInputElement>('input')!.value).toBe('10.08.2026')
    expect(dialog()!.textContent).not.toContain(message)
  })
})
