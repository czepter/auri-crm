// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import QuoteExtendSlideOver from './QuoteExtendSlideOver.vue'

const patchMock = vi.fn()
const clearErrorsMock = vi.fn()

vi.mock('@inertiajs/vue3', () => ({
  usePage: () => ({ props: { studioTimezone: 'Europe/Berlin' } }),
  useForm: (initial: Record<string, unknown>) => {
    const form: Record<string, unknown> & {
      processing: boolean
      errors: Record<string, string>
      clearErrors: typeof clearErrorsMock
      setError: (key: string, value: string) => void
      patch: (url: string, options: Record<string, unknown>) => void
    } = {
      ...initial,
      processing: false,
      errors: {},
      clearErrors: clearErrorsMock,
      setError: (key: string, value: string) => {
        form.errors[key] = value
      },
      patch: (url: string, options: Record<string, unknown>) => {
        patchMock(url, { valid_until: form.valid_until, expected_valid_until: form.expected_valid_until }, options)
      },
    }

    return form
  },
}))

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 20))
  await nextTick()
}

const sampleQuote = {
  id: 'q-1',
  number: 'AN-2026-4',
  status: 'sent',
  statusLabel: 'Gesendet',
  isAddendum: false,
  predecessorNumber: null,
  validUntil: '2027-01-01',
  imported: false,
} as App.Quotes.Data.QuoteData

describe('QuoteExtendSlideOver', () => {
  let app: ReturnType<typeof createApp> | undefined

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T12:00:00+01:00') })
  })

  afterEach(() => {
    vi.useRealTimers()
    app?.unmount()
    document.body.innerHTML = ''
    patchMock.mockReset()
    clearErrorsMock.mockReset()
  })

  it('shows silent-extend hint, applies presets, submits PATCH with expected_valid_until, and closes on Escape', async () => {
    const root = document.createElement('div')
    document.body.append(root)

    app = createApp(
      defineComponent({
        components: { QuoteExtendSlideOver },
        setup() {
          const open = ref(false)
          const btn = ref<HTMLButtonElement | null>(null)
          return { open, btn, sampleQuote }
        },
        template: `
          <div>
            <button ref="btn" type="button" data-test="trigger" @click="open = true">Verlängern</button>
            <QuoteExtendSlideOver
              v-model:open="open"
              :quote="sampleQuote"
              recipient-name="Familie Osterhoff"
              :return-focus-to="() => btn"
            />
          </div>
        `,
      }),
    )
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    const trigger = root.querySelector<HTMLButtonElement>('[data-test="trigger"]')!
    trigger.focus()
    trigger.click()
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')
    expect(dialog).not.toBeNull()
    expect(dialog!.textContent).toContain('Gültigkeit verlängern')
    expect(dialog!.textContent).not.toContain('Das Paar bekommt keine Mail.')
    expect(dialog!.textContent).toContain('01.01.2027')

    const preset7 = [...dialog!.querySelectorAll('button')].find((b) => b.textContent?.includes('+7 Tage'))!
    preset7.click()
    await settle()

    const form = dialog!.querySelector('form')!
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(patchMock).toHaveBeenCalledTimes(1)
    expect(patchMock.mock.calls[0][0]).toBe('/angebote/q-1/gueltigkeit')
    expect(patchMock.mock.calls[0][1]).toEqual({
      valid_until: '2027-01-08',
      expected_valid_until: '2027-01-01',
    })

    dialog!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await settle()

    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(document.activeElement).toBe(trigger)
  })
})
