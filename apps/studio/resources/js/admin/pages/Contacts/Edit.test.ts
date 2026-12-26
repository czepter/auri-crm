// @vitest-environment happy-dom
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { toast } from 'vue-sonner'
import { router, setPage, usePage } from '../../../../../.storybook/inertia'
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

it.each([
    { shares: true, connected: meta.args!.connected! },
    { shares: false, connected: [] },
])('names the shared addresses in the erasure dialog only when a project stays (shares: $shares)', async ({ shares, connected }) => {
    setPage({})
    const erase = vi.spyOn(router, 'post')
    const app = createApp(Edit, { ...meta.args!, connected, keptTitles: [] } as never)
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.body.appendChild(document.createElement('div'))
    app.mount(root)
    const settle = async () => {
        await new Promise((resolve) => setTimeout(resolve, 0))
        await nextTick()
    }
    const dialog = () => document.querySelector('[role="alertdialog"]')
    const inDialog = (label: string) => [...dialog()!.querySelectorAll('button')].find((node) => node.textContent?.trim() === label)!
    const open = async () => {
        ;[...root.querySelectorAll('button')].find((node) => node.textContent?.trim() === de.contacts.dsgvoErase)!.click()
        await settle()
    }

    await open()
    expect(dialog()!.textContent?.includes(de.contacts.shareAddressesEnd)).toBe(shares)
    inDialog(de.common.cancel).click()
    await settle()
    expect(erase).not.toHaveBeenCalled()

    await open()
    inDialog(de.contacts.dsgvoErase).click()
    expect(erase).toHaveBeenCalledOnce()
    expect(erase).toHaveBeenCalledWith(`/kontakte/${meta.args!.contact!.id}/dsgvo/loeschen`, {}, { onError: expect.any(Function) })

    erase.mockRestore()
    app.unmount()
    root.remove()
})

it('shows the error when erasing a contact with a shared project fails', async () => {
    setPage({})
    const failed = 'Löschen fehlgeschlagen. Es wurde nichts gelöscht.'
    const erase = vi.spyOn(router, 'post').mockImplementation(((_url: string, _data: object, options: { onError: (errors: Record<string, string>) => void }) => {
        options.onError({ erase: failed })
    }) as never)
    const error = vi.spyOn(toast, 'error')
    const app = createApp(Edit, { ...meta.args!, keptTitles: [] } as never)
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.body.appendChild(document.createElement('div'))
    app.mount(root)
    const settle = async () => {
        await new Promise((resolve) => setTimeout(resolve, 0))
        await nextTick()
    }

    ;[...root.querySelectorAll('button')].find((node) => node.textContent?.trim() === de.contacts.dsgvoErase)!.click()
    await settle()
    const dialog = document.querySelector('[role="alertdialog"]')!
    expect(dialog.textContent).toContain(de.contacts.shareAddressesEnd)
    ;[...dialog.querySelectorAll('button')].find((node) => node.textContent?.trim() === de.contacts.dsgvoErase)!.click()

    expect(erase).toHaveBeenCalledOnce()
    expect(error).toHaveBeenCalledWith(failed)

    erase.mockRestore()
    error.mockRestore()
    app.unmount()
    root.remove()
})
