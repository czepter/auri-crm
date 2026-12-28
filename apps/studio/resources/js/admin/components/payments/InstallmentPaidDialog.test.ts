// @vitest-environment happy-dom
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import InstallmentPaidDialog from './InstallmentPaidDialog.vue'

type PostOptions = {
  preserveScroll?: boolean
  onSuccess?: () => void
  onError?: (errors: Record<string, string>) => void
}

const post = vi.hoisted(() => vi.fn())
const toastError = vi.hoisted(() => vi.fn())
const respond = vi.hoisted(() => ({ with: (_form: Record<string, unknown>, _options: PostOptions) => {} }))

vi.mock('vue-sonner', () => ({
  toast: { error: toastError },
}))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    useForm: <T extends Record<string, unknown>>(initialData: T) => {
      const form = inertia.useForm(initialData)
      let transformer: ((data: T) => unknown) | null = null

      return Object.assign(form, {
        transform: (fn: (data: T) => unknown) => {
          transformer = fn
          return form
        },
        post: (url: string, options: PostOptions = {}) => {
          const raw = form.data() as T
          const payload = transformer ? transformer(raw) : raw
          transformer = null
          post(url, payload, { preserveScroll: options.preserveScroll })
          respond.with(form as unknown as Record<string, unknown>, options)
        },
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
  toastError.mockClear()
  respond.with = () => {}
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')

describe('InstallmentPaidDialog', () => {
  it('refreshes amount and snapshots expected_remaining on open', async () => {
    respond.with = (_form, options) => options.onSuccess?.()

    const remaining = ref(50_000)
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        installmentId: 'ra-1',
        subject: 'RE-2026-1',
        remaining: remaining.value,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    // Remaining drops before opening the dialog.
    remaining.value = 30_000
    await settle()

    root.querySelector('button')!.click()
    await settle()

    const input = dialog()!.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    expect(input.value).toBe('300.00')

    dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith(
      '/raten/ra-1/bezahlt',
      expect.objectContaining({ amount: 30_000, expected_remaining: 30_000 }),
      { preserveScroll: true },
    )
    app.unmount()
  })

  it('surfaces conflict error via toast when the dialog unmounts after Tab 1 already settled the invoice', async () => {
    const message = 'Zahlung wurde zwischenzeitlich geändert. Offen: 0,00 €.'
    const visible = ref(true)
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => (visible.value
        ? h(InstallmentPaidDialog, {
            open: true,
            bare: true,
            installmentId: 'ra-2',
            subject: 'RE-2026-2',
            remaining: 50_000,
          })
        : null),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    respond.with = (form, options) => {
      form.errors = { amount: message }
      // Inertia reload flips v-if="live && unpaid" to false, unmounting the dialog.
      visible.value = false
      options.onError?.({ amount: message })
    }

    dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(dialog()).toBeNull()
    expect(toastError).toHaveBeenCalledWith(message)
    app.unmount()
  })

  it('closes and surfaces errors.installment via toast when the rate was cancelled', async () => {
    const message = 'Stornierte Rate: keine Zahlung möglich'
    respond.with = (form, options) => {
      form.errors = { installment: message }
      options.onError?.({ installment: message })
    }

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        installmentId: 'ra-3',
        subject: 'RE-2026-3',
        remaining: 50_000,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    root.querySelector('button')!.click()
    await settle()

    dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(dialog()).toBeNull()
    expect(toastError).toHaveBeenCalledWith(message)
    app.unmount()
  })

  it('shows inline amount error without toast when dialog stays open after partial payment conflict', async () => {
    const message = 'Zahlung wurde zwischenzeitlich geändert. Offen: 300,00 €.'
    respond.with = (form, options) => {
      form.errors = { amount: message }
      options.onError?.({ amount: message })
    }

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        installmentId: 'ra-4',
        subject: 'RE-2026-4',
        remaining: 50_000,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    root.querySelector('button')!.click()
    await settle()

    dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(dialog()).not.toBeNull()
    expect(dialog()!.textContent).toContain(message)
    expect(toastError).not.toHaveBeenCalled()
    app.unmount()
  })
})
