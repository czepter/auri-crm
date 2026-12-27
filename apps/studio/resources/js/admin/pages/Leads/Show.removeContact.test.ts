// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/vue3')>()

    return {
        ...actual,
        usePage: () => ({
            props: { auth: { user: { name: 'Team Nordlicht' }, can: [] }, nav: {}, brand: 'Atelier Nordlicht', recent: [] },
            url: '/anfragen/p-brandt',
        }),
    }
})

let app: ReturnType<typeof createApp>

const settle = async (ms = 0) => {
    await new Promise((resolve) => setTimeout(resolve, ms))
    await nextTick()
}

const card = () => [...document.querySelectorAll('section')].find((node) => node.querySelector('h2')?.textContent?.trim() === de.contacts.title)!
const buttons = (label: string) => [...card().querySelectorAll('button')].filter((node) => node.textContent?.trim() === label)

async function openEditor() {
    const app = createApp(Show, meta.args as never)
    app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(document.body.appendChild(document.createElement('div')))
    await settle()

    const edit = card().querySelector('header button') as HTMLButtonElement
    edit.click()
    await settle()

    return app
}

beforeEach(() => {
    Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() }, configurable: true })
})

afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
})

describe('Kontaktkarte der Anfrage', () => {
    it('asks before removing a contact: nothing on cancel, DELETE on confirm', async () => {
        const remove = vi.spyOn(router, 'delete').mockImplementation((() => {}) as never)
        app = await openEditor()
        const dialog = () => document.querySelector('[role="alertdialog"]')
        const inDialog = (label: string) => [...dialog()!.querySelectorAll('button')].find((node) => node.textContent?.trim() === label)!

        buttons(de.common.remove)[0].click()
        await settle()
        expect(dialog()!.textContent).toContain(de.contacts.shareAddressesEnd)
        inDialog(de.common.cancel).click()
        await settle()
        expect(remove).not.toHaveBeenCalled()

        buttons(de.common.remove)[0].click()
        await settle()
        inDialog(de.common.remove).click()
        expect(remove).toHaveBeenCalledOnce()
        expect(remove.mock.calls[0][0]).toMatch(/^\/anfragen\/p-brandt\/kontakte\/.+/)
    })
})
