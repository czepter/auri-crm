import { describe, expect, it } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import ProjectUpcoming from './ProjectUpcoming.vue'


const item = (kind: string, over: Partial<App.Crm.Data.UpcomingData> = {}) => ({
    key: kind, kind, title: 'RE-2026-1', date: '2027-01-09', overdue: false, days: 0, amount: null, href: '/x', ...over,
})

async function render(items: App.Crm.Data.UpcomingData[]) {
    const app = createSSRApp(ProjectUpcoming, { items })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

    return (await renderToString(app)).replace(/\u00a0/g, ' ')
}

describe('ProjectUpcoming', () => {
    it('writes out what is overdue and folds everything past three', async () => {
        const html = await render([
            item('invoiceOverdue', { overdue: true, days: 4, amount: 119000 }),
            item('shoot', { title: 'Trauung' }),
            item('quoteExpiring', { title: 'AN-2026-5' }),
            item('task', { title: 'Vierte' }),
        ])

        expect(html).toContain('RE-2026-1 ist seit 4 Tagen überfällig · 1.190 €')
        expect(html).toContain('Trauung am Sa., 09.01.2027')
        expect(html).toContain('AN-2026-5 läuft am 09.01. ab')
        expect(html).not.toContain('Vierte')
        expect(html).toContain('1 weitere anzeigen')
    })

    it('says so when nothing is open', async () => {
        expect(await render([])).toContain('Gerade ist nichts offen.')
    })
})
