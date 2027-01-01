// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import VatForm from './VatForm.vue'

const errors = vi.hoisted(() => ({ value: {} as Record<string, string> }))

vi.mock('@inertiajs/vue3', async (importOriginal) => {
  const { reactive } = await import('vue')

  return {
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: errors.value, setError: () => {}, clearErrors: () => {} }),
  }
})

function mount(props: Record<string, unknown> = {}) {
  const app = createApp(VatForm, { settings: { vatMode: 'standard', vatRate: 1900, pricesIncludeVat: true }, ...props } as never)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  const root = document.createElement('div')
  app.mount(root)

  return root
}

describe('VatForm', () => {
  it('says why the tax status was refused', async () => {
    errors.value = { vat_mode: 'Kein Rückwechsel' }
    const root = mount()
    await nextTick()

    expect(root.textContent).toContain('Kein Rückwechsel')
    errors.value = {}
  })

  it('offers the reduced rate and names the planned ones', () => {
    const root = mount({ reducedRate: 700, plannedRates: [{ category: 'reduced', rate: 500, validFrom: '2027-07-01' }] })

    expect(root.querySelector<HTMLInputElement>('#v-satz-reduced')!.value).toBe('7,00')
    expect(root.textContent).toMatch(/5 % ab .*2027/)
  })
})
