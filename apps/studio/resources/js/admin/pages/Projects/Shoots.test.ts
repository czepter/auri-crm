// @vitest-environment happy-dom
import { expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import Shoots from './Shoots.vue'
import meta from './Shoots.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

it('puts the add button below the tabs, in the filter row', async () => {
  setPage({})
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(Shoots, { ...meta.args, header: { ...meta.args.header, canManageShoots: true } }) })
  Object.assign(app.config.globalProperties, { $page: usePage() })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  await nextTick()

  const add = [...document.querySelectorAll('button')].find((el) => el.textContent?.trim() === `+ ${de.project.shootAdd}`)!

  expect(document.querySelector(`nav a[href="${meta.args.header.tabs[0]!.href}"]`)!.compareDocumentPosition(add) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  expect(add.parentElement!.querySelector(':scope > [data-slot=choice-group]')).not.toBeNull()
})
