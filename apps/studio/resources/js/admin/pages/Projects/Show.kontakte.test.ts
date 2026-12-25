// @vitest-environment happy-dom
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
vi.stubGlobal('fetch', () => new Promise(() => {}))
Object.defineProperty(document, 'fonts', { value: { ready: new Promise(() => {}) } })

it('writes the roles in the Kunde fields as labels, free ones as typed', async () => {
    setPage({})
    const header = meta.args!.header!
    const people = [header.people[0], { ...header.people[1], role: 'Trauzeugin' }]
    const app = createApp(Show, { ...meta.args, header: { ...header, canManageShoots: true, people } } as never)
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(document.body.appendChild(document.createElement('div')))

    ;[...document.querySelectorAll<HTMLButtonElement>('#kunde button')].find((node) => node.textContent?.trim() === de.lead.edit)!.click()
    await nextTick()

    expect([...document.querySelectorAll<HTMLInputElement>('#kunde input[list="rollen"]')].map((node) => node.value)).toEqual(['Hauptkontakt', 'Trauzeugin'])
    app.unmount()
})
