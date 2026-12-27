// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import PaymentPlanDialog from './PaymentPlanDialog.vue'

vi.mock('@inertiajs/vue3', async () => await import('../../../../../.storybook/inertia'))

afterEach(() => {
  document.body.innerHTML = ''
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

const rate = (id: string, extra: Record<string, unknown>) => ({
  id, amount: 35_700, dueOn: '2026-09-01', status: 'scheduled', invoiceNumber: null, quoteNumber: null, unclear: false, ...extra,
})

async function open(takesNewRates: boolean) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(PaymentPlanDialog, {
      plan: { id: 'z-1', total: 71_400, settledOn: null, takesNewRates, installments: [rate('r-1', { quoteNumber: 'AN-1' }), rate('r-2', { unclear: true })] } as never,
    }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await settle()
  root.querySelector('button')!.click()
  await settle()
  return document.body.textContent ?? ''
}

it('names each rate its quote and adds none across several quotes', async () => {
  const text = await open(false)

  expect(text).toContain('Angebot AN-1')
  expect(text).toContain('Zuordnung unklar')
  expect(text).not.toContain('Rate hinzufügen')
})

it('adds a rate with one quote', async () => {
  expect(await open(true)).toContain('Rate hinzufügen')
})
