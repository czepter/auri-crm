// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { router } from '../../../../../.storybook/inertia'
import { leadHeader } from '../../pages/__stories__/fixtures'
import ProjectShell from './ProjectShell.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

afterEach(() => {
  document.body.innerHTML = ''
})

const settle = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
}

const byText = (selector: string, text: string) =>
  [...document.querySelectorAll<HTMLElement>(selector)].find((el) => el.textContent?.trim() === text)!

it('deletes the inquiry on a plain click in the confirm dialog', async () => {
  const destroy = vi.spyOn(router, 'delete')
  const root = document.createElement('div')
  document.body.append(root)
  createApp({ render: () => h(ProjectShell, { header: leadHeader, active: 'overview' }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await settle()

  const trigger = document.querySelector<HTMLElement>(`button[aria-label="${de.project.more}"]`)!
  trigger.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Enter' }))
  await settle()
  byText('[role=menuitem]', de.project.deleteMenu).click()
  await settle()

  byText('[role=alertdialog] button', de.common.delete).click()
  await settle()

  expect(destroy).toHaveBeenCalledWith(`/auftraege/${leadHeader.id}`, expect.anything())
})
