// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { usePage, setPage } from '../../../../../.storybook/inertia'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))

it('offers the storno outside the payment card', () => {
  vi.stubGlobal('fetch', () => new Promise(() => {}))
  setPage({}, meta.parameters.url)
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(Show, meta.args) })
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)

  const payment = [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === de.quotes.payment)!
  const storno = [...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === de.payments.stornoAction)!

  expect(payment).toBeTruthy()
  expect(storno).toBeTruthy()
  expect(payment.contains(storno)).toBe(false)

  app.unmount()
})
