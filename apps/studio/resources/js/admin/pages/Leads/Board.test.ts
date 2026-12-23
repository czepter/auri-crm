// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import de from '../../../locales/de.json'
import Board from './Board.vue'
import meta, { Leer } from './Board.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))

let app: ReturnType<typeof createApp>

function mount(args: Record<string, unknown>) {
  setPage({}, '/anfragen')
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(Board, { ...meta.args, ...args }) })
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  return root
}

async function search(root: HTMLElement, value: string) {
  const input = root.querySelector<HTMLInputElement>(`input[aria-label="${de.board.searchPlaceholder}"]`)!
  input.value = value
  input.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('Anfragen empty states', () => {
  afterEach(() => {
    app.unmount()
    document.body.replaceChildren()
  })

  it.each(['board', 'liste'])('offers to create one in the %s view', (view) => {
    const root = mount({ ...Leer.args, view })

    expect(root.textContent).toContain(de.board.empty)
    expect(root.querySelector('a[data-variant="default"][href="/anfragen/neu"]')).not.toBeNull()
    expect(root.querySelector('section.snap-start, table')).toBeNull()
  })

  it('tells a filter without matches apart and resets it', async () => {
    const root = mount({ view: 'liste' })
    await search(root, 'niemand')

    expect(root.textContent).toContain(de.board.noMatches)
    expect(root.textContent).not.toContain(de.board.empty)
    expect(root.querySelector('table')).toBeNull()

    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === de.projects.reset)!.click()
    await nextTick()

    expect(root.querySelectorAll('tbody a').length).toBeGreaterThan(0)
  })
})
