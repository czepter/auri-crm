// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import QuoteList from './QuoteList.vue'

vi.mock('@inertiajs/vue3', async () => await import('../../../../../.storybook/inertia'))

afterEach(() => {
  document.body.innerHTML = ''
})

async function mount(canManagePaymentPlan: boolean, settledOn: string | null = null) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(QuoteList, {
      projectId: 'p-7',
      canManageQuotes: false,
      canManagePaymentPlan,
      quotes: [],
      payments: {
        number: 'AN-1',
        rows: [
          { label: 'Anzahlung', amount: 35_700, quoteNumber: 'AN-1', unclear: false },
          { label: 'Restbetrag', amount: 83_300, quoteNumber: null, unclear: true },
        ],
        plan: { id: 'z-1', total: 119_000, settledOn, takesNewRates: true, installments: [] },
      } as never,
    }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await nextTick()
  return root
}

const edit = (root: HTMLElement) => [...root.querySelectorAll('button')].find((el) => el.textContent?.trim() === 'Bearbeiten')

it('offers to edit the open plan and names each rate its quote', async () => {
  const root = await mount(true)

  expect(edit(root)).toBeDefined()
  expect(root.textContent).toContain('Angebot AN-1')
  expect(root.textContent).toContain('Zuordnung unklar')
})

it.each([
  ['without the right', false, null],
  ['on a settled plan', true, '2026-08-20'],
])('has no edit button %s', async (_, canManage, settledOn) => {
  expect(edit(await mount(canManage, settledOn))).toBeUndefined()
})
