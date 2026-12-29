// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'

type PostOptions = {
  preserveScroll?: boolean
  onSuccess?: () => void
  onError?: (errors: Record<string, string>) => void
}

const post = vi.hoisted(() => vi.fn())

vi.mock('vue-sonner', () => ({
  toast: { error: vi.fn(), success: vi.fn() },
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
          options.onSuccess?.()
        },
      })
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
  await nextTick()
}

describe('AURIC-816 Board 42 InstallmentPaidDialog', () => {
  it('omits the AI-slop notice block, posts to invoice payment route with send_thanks, and exposes partial payment mail preview', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        open: true,
        bare: true,
        invoiceId: 'inv-816',
        installmentId: 'ra-816',
        subject: 'RE-2026-14',
        recipient: 'Lena Meier',
        recipientEmail: 'lena@example.test',
        remaining: 39_000,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog.textContent).not.toContain('Danach ist die Rechnung bezahlt')
    expect(dialog.textContent).not.toContain('Die offene Erinnerung verschwindet aus deinem Start')
    expect(dialog.textContent).toContain('Kurz bedanken')
    expect(dialog.textContent).toContain('Lena Meier')

    const amountInput = dialog.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    amountInput.value = '150,00'
    amountInput.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()

    expect(dialog.textContent).toContain('240,00')

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith(
      '/rechnungen/inv-816/zahlung',
      expect.objectContaining({
        amount: 15_000,
        expected_remaining: 39_000,
        send_thanks: true,
      }),
      { preserveScroll: true },
    )
    app.unmount()
  })

  it('allows unchecking the thank-you mail before saving', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(InstallmentPaidDialog, {
        open: true,
        bare: true,
        invoiceId: 'inv-816',
        installmentId: 'ra-816',
        subject: 'RE-2026-14',
        recipient: 'Lena Meier',
        recipientEmail: 'lena@example.test',
        remaining: 39_000,
      }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    const checkbox = dialog.querySelector<HTMLButtonElement | HTMLInputElement>('[role="checkbox"], input[type="checkbox"]')!
    checkbox.click()
    await settle()

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(post).toHaveBeenCalledWith(
      '/rechnungen/inv-816/zahlung',
      expect.objectContaining({
        send_thanks: false,
      }),
      { preserveScroll: true },
    )
    app.unmount()
  })
})
