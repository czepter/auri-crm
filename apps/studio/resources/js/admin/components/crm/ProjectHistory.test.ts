// @vitest-environment happy-dom
import { createApp, defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import ProjectHistory from './ProjectHistory.vue'

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { user: null }, studioTimezone: 'Europe/Berlin', soloStudio: false } }),
    Link: defineComponent({ props: ['href'], setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()) }),
}))

const row = (key: string, over: Partial<App.Crm.Data.CaseHistoryRowData> = {}): App.Crm.Data.CaseHistoryRowData => ({
    key, day: '2026-09-01', kind: 'quote', label: key, actor: null, at: '2026-09-01T12:32:00+00:00', hasTime: true, href: null, items: [], ...over,
})
const respond = (body: unknown, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status }))
const settle = () => new Promise((resolve) => setTimeout(resolve, 10))

async function mount() {
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp(ProjectHistory, { projectId: 'p1' })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.config.globalProperties.$page = { props: {} } as typeof app.config.globalProperties.$page
    app.mount(root)
    await settle()

    return root
}

const click = async (root: HTMLElement, label: string) => {
    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === label)?.click()
    await settle()
}

afterEach(() => {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
})

describe('ProjectHistory', () => {
    it('links what has a target and names who and when', async () => {
        vi.stubGlobal('fetch', () => respond({
            rows: [row('Rechnung RE-1 gesendet', { href: '/rechnungen/i1' }), row('Ohne Zeit', { hasTime: false, actor: 'Fiona' })],
            next: null,
        }))
        const root = await mount()

        expect(root.querySelector('a')?.getAttribute('href')).toBe('/rechnungen/i1')
        expect(root.textContent).toContain('Automatisch · 14:32')
        expect(root.textContent).not.toContain('Fiona ·')
    })

    it('opens a folded row', async () => {
        const item = { key: 'i', label: 'Angebot AN-1 gesendet', at: '2026-09-01T12:32:00+00:00', hasTime: true, href: null }
        vi.stubGlobal('fetch', () => respond({ rows: [row('2 Angebote gesendet', { items: [item] })], next: null }))
        const root = await mount()
        await click(root, '2 Angebote gesendet')

        expect(root.querySelector('[aria-expanded="true"]')).not.toBeNull()
        expect(root.textContent).toContain('Angebot AN-1 gesendet')
    })

    it('keeps what is loaded when more fails, then appends and focuses the first new row', async () => {
        const answers = [
            respond({ rows: [row('erste')], next: 'c' }),
            respond({}, 500),
            respond({ rows: [row('zweite', { href: '/angebote/q' })], next: null }),
        ]
        vi.stubGlobal('fetch', () => answers.shift())
        const root = await mount()

        await click(root, 'Mehr anzeigen')
        expect(root.textContent).toContain('erste')
        expect(root.textContent).toContain('Weitere Einträge konnten nicht geladen werden.')

        await click(root, 'Erneut versuchen')
        expect(document.activeElement?.textContent).toBe('zweite')
    })

    it('offers a retry when the first page fails', async () => {
        vi.stubGlobal('fetch', () => respond({}, 500))
        const root = await mount()

        expect(root.textContent).toContain('Der Verlauf konnte nicht geladen werden.')
        expect(root.textContent).toContain('Erneut versuchen')
    })
})
