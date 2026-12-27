// @vitest-environment happy-dom
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import DeviationNotice from './DeviationNotice.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => ({
  ...(await import('../../../../../.storybook/inertia')),
  router: { post },
}))

const deviation = { quote: 'AN-2026-1', billed: 129_000, gross: 119_000, difference: 10_000 }

function mount(rows: unknown[]) {
  const root = document.createElement('div')
  createApp(DeviationNotice, { rows }).use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)

  return root
}

it('names both totals and confirms the difference of the issued invoice', async () => {
  const root = mount([{ id: 'r-1', deviation: null }, { id: 'r-2', deviation: { ...deviation, invoiceId: 'in-2' } }])

  expect(root.textContent).toContain('AN-2026-1')
  expect(root.textContent).toContain('1.290,00')
  expect(root.textContent).toContain('1.190,00')
  expect(root.textContent).toContain('100,00')

  root.querySelector('button')!.click()
  await nextTick()

  expect(post).toHaveBeenCalledWith('/rechnungen/in-2/abweichung', {}, { preserveScroll: true })
})

it('leaves a rate that is not issued yet to the dialog', () => {
  expect(mount([{ id: 'r-2', deviation: { ...deviation, invoiceId: null } }]).textContent).toBe('')
})
