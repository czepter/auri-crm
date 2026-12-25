// @vitest-environment happy-dom
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import de from '@/locales/de.json'
import Edit from './Edit.vue'
import meta from './Edit.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
vi.stubGlobal('fetch', () => new Promise(() => {}))

it('writes a free role as typed, on connected people and projects', async () => {
    setPage({})
    const args = meta.args!
    const app = createApp(Edit, {
        ...args,
        connected: [{ ...args.connected![0], role: 'Trauzeugin' }],
        projects: [{ ...args.projects![0], role: 'Trauredner' }],
    } as never)
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.body.appendChild(document.createElement('div'))
    app.mount(root)

    expect(root.textContent).toContain('Trauzeugin')
    expect(root.textContent).not.toContain('contacts.role')

    ;[...root.querySelectorAll('button')].find((node) => node.textContent?.trim() === de.contacts.tab.bookings)!.click()
    await nextTick()

    expect(root.textContent).toContain('Trauredner')
    expect(root.textContent).not.toContain('contacts.role')
    app.unmount()
})
