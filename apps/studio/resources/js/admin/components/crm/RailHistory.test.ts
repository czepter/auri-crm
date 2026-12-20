import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import RailHistory from './RailHistory.vue'

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { auth: { user: null } } }),
}))

const event = (index: number, body: string, href: string | null = null) => ({
    key: `event-${index}`,
    at: `2026-12-${String(10 + index).padStart(2, '0')}T10:00:00+01:00`,
    body,
    author: null,
    system: true,
    note: null,
    href,
})

async function render(entries: ReturnType<typeof event>[]) {
    const app = createSSRApp(RailHistory, { entries })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

    return renderToString(app)
}

describe('RailHistory', () => {
    it('links invoice entries, the pinned origin included', async () => {
        const html = await render([
            event(0, 'Rechnung RE-2026-1 ausgestellt', '/rechnungen/inv_1'),
            ...[1, 2, 3].map((index) => event(index, `Phase ${index}`)),
            event(4, 'Rechnung RE-2026-2 gesendet', '/rechnungen/inv_2'),
            event(5, 'Rechnung gesendet'),
        ])

        expect(html).toMatch(/<a [^>]*href="\/rechnungen\/inv_2"[^>]*>(<!--[^>]*-->)*Rechnung RE-2026-2 gesendet/)
        expect(html).toMatch(/<a [^>]*href="\/rechnungen\/inv_1"[^>]*>(<!--[^>]*-->)*Rechnung RE-2026-1 ausgestellt/)
        expect(html).not.toMatch(/<a [^>]*>(<!--[^>]*-->)*Rechnung gesendet/)
        expect(html).toContain('Rechnung gesendet')
    })
})
