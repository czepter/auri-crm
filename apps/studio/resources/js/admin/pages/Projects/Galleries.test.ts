// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import Galleries from './Galleries.vue'
import meta from './Galleries.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

let app: ReturnType<typeof createApp>

async function mount(args: Partial<typeof meta.args> = {}) {
  setPage({})
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(Galleries, { ...meta.args, ...args }) })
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
// The per-shoot buttons share the label; the general one comes first.
const createButtons = () => [...document.querySelectorAll('button')].filter((el) => el.textContent?.trim() === de.galleries.create)

it('puts the create button between the tabs and the galleries', async () => {
  await mount({ header: { ...meta.args.header, canManageShoots: true } })
  const add = createButtons()[0]!

  expect(follows(tabs(), add)).toBe(true)
  expect(follows(add, document.querySelector(`a[href="/galerien/${meta.args.galleries[0]!.id}"]`)!)).toBe(true)
})

it('renders no create button without the right to manage shoots', async () => {
  await mount({ header: { ...meta.args.header, canManageShoots: false } })

  expect(createButtons()).toHaveLength(0)
})
