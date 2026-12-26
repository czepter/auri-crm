// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import type { VisitOptions } from '@inertiajs/core'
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

const sophie = { id: 'c-sophie-00000000000000000', name: 'Sophie Brandt', email: 'sophie@example.test', phone: null, projectCount: 0 }

type Call = { url: string; data: Record<string, unknown>; options: VisitOptions }
let calls: Call[]
let app: ReturnType<typeof createApp>

const settle = async (ms = 0) => {
    await new Promise((resolve) => setTimeout(resolve, ms))
    await nextTick()
}

const card = () => [...document.querySelectorAll('section')].find((node) => node.querySelector('h2')?.textContent?.trim() === de.contacts.title)!
const buttons = (label: string) => [...card().querySelectorAll('button')].filter((node) => node.textContent?.trim() === label)
const button = (label: string) => buttons(label).at(-1)!
const field = (label: string) => [...card().querySelectorAll<HTMLElement>('[data-field]')].filter((node) => node.querySelector('label')?.textContent?.trim() === label)

async function type(input: HTMLInputElement, value: string) {
    input.value = value
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()
}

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

async function pickSophie(role: string) {
    button(de.lead.contactAdd).click()
    await settle()
    await type(card().querySelector<HTMLInputElement>('input[type="search"]')!, 'Soph')
    await settle(300)
    ;[...card().querySelectorAll('button')].find((node) => node.textContent?.includes('Sophie Brandt'))!.click()
    await settle()
    const roles = field(de.leads.role)
    await type(roles.at(-1)!.querySelector('input')!, role)
}

beforeEach(() => {
    calls = []
    Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() }, configurable: true })
    vi.stubGlobal('fetch', vi.fn(async () => ({ json: async () => ({ contacts: [sophie] }) })))
    for (const method of ['patch', 'post'] as const) {
        vi.spyOn(router, method).mockImplementation(((url: string, data: Record<string, unknown>, options: VisitOptions) => {
            calls.push({ url, data, options })
        }) as never)
    }
})

afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
})

describe('Kontaktkarte der Anfrage', () => {
    it('saves the picked contact with its role on "Speichern"', async () => {
        app = await openEditor()
        await pickSophie('Trauzeugin')

        button(de.common.save).click()

        expect(calls).toHaveLength(1)
        expect(calls[0].url).toBe('/anfragen/p-brandt')
        expect(calls[0].data.contact).toEqual({ contact_id: sophie.id, name: 'Sophie Brandt', email: null, phone: null, role: 'Trauzeugin' })
    })

    it('saves a newly typed contact on "Speichern"', async () => {
        app = await openEditor()
        button(de.lead.contactAdd).click()
        await settle()
        await type(card().querySelector<HTMLInputElement>('input[type="search"]')!, 'Mara Ost')
        await settle(300)
        ;[...card().querySelectorAll('button')].find((node) => node.textContent?.includes('Mara Ost') && node.textContent?.includes('+'))!.click()
        await settle()
        await type(field(de.leads.email).at(-1)!.querySelector('input')!, 'mara@example.test')

        button(de.common.save).click()

        expect(calls[0].data.contact).toEqual({ contact_id: null, name: 'Mara Ost', email: 'mara@example.test', phone: null, role: null })
    })

    it('stays open with the input and the reason when the new contact fails', async () => {
        app = await openEditor()
        await pickSophie('Trauzeugin')

        button(de.common.save).click()
        calls[0].options.onError!({ 'contact.contact_id': 'Sophie Brandt ist schon eingetragen.' })
        calls[0].options.onFinish!({} as never)
        await settle()

        expect(card().textContent).toContain('Sophie Brandt ist schon eingetragen.')
        expect(buttons(de.common.save)).toHaveLength(1)
        expect(card().textContent).toContain('Sophie Brandt')
        expect((field(de.leads.role).at(-1)!.querySelector('input') as HTMLInputElement).value).toBe('Trauzeugin')
    })

    it('sends only the existing people when the new row is empty, and nothing on cancel', async () => {
        app = await openEditor()
        button(de.lead.contactAdd).click()
        await settle()

        button(de.common.save).click()
        expect(calls[0].data).not.toHaveProperty('contact')
        expect((calls[0].data.people as unknown[]).length).toBe(3)
        calls[0].options.onFinish!({} as never)
        await settle()

        calls = []
        await pickSophie('Trauzeugin')
        button(de.common.cancel).click()
        await settle()

        expect(calls).toHaveLength(0)
    })

    it('sends once on a double click and never twice for "+ Kontakt" then "Speichern"', async () => {
        app = await openEditor()
        await pickSophie('Trauzeugin')

        button(de.common.save).click()
        button(de.common.save).click()
        expect(calls).toHaveLength(1)
        calls[0].options.onFinish!({} as never)
        await settle()

        calls = []
        buttons(de.lead.contactAdd).at(-1)!.click()
        expect(calls).toHaveLength(1)
        expect(calls[0].url).toBe('/anfragen/p-brandt/kontakte')
        await calls[0].options.onSuccess!({} as never)
        calls[0].options.onFinish!({} as never)
        await settle()

        button(de.common.save).click()
        expect(calls[1].data).not.toHaveProperty('contact')
    })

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

    it('shows role labels and sends the stored value back unchanged', async () => {
        app = await openEditor()
        const roles = field(de.leads.role).map((node) => (node.querySelector('input') as HTMLInputElement).value)

        expect(roles).toEqual(['Hauptkontakt', 'Partner', 'Dienstleister'])

        button(de.common.save).click()

        expect((calls[0].data.people as { role: string }[]).map((person) => person.role)).toEqual(['primary', 'partner', 'vendor'])
    })
})
