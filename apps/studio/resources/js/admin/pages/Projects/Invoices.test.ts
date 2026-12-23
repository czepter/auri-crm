// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import Invoices from './Invoices.vue'
import meta from './Invoices.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

let app: ReturnType<typeof createApp>

async function mount(args: Partial<typeof meta.args> = {}) {
  setPage({})
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(Invoices, { ...meta.args, ...args }) })
  Object.assign(app.config.globalProperties, { $page: usePage() })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  await nextTick()
}

afterEach(() => {
  app.unmount()
  document.body.innerHTML = ''
})

const follows = (a: Element, b: Element) => Boolean(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING)
const tabs = () => document.querySelector(`nav a[href="${meta.args.header.tabs[0]!.href}"]`)!
const actions = (label: string) => [...document.querySelectorAll('a, button')].filter((el) => el.textContent?.trim() === label)
const both = () => [actions(de.uploads.invoice), actions(de.invoicesOverview.create)] as const

it('puts both actions once below the tabs, upload first', async () => {
  await mount()
  const [upload, create] = both()

  expect([upload.length, create.length]).toEqual([1, 1])
  expect(follows(tabs(), upload[0]!)).toBe(true)
  expect(follows(upload[0]!, create[0]!)).toBe(true)
})

it('offers each action once without invoices', async () => {
  await mount({ invoices: [] })

  expect(both().map((found) => found.length)).toEqual([1, 1])
})
