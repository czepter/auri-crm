import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Retention from './Retention.vue'
import meta from './Retention.stories'

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/admin/components/settings/SettingsNav.vue', () => ({ default: { template: '<nav />' } }))
vi.mock('@/ui/page/FormShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))

async function render(policy: Partial<App.Privacy.Data.RetentionPolicyData> = {}) {
    const app = createSSRApp(Retention, { ...meta.args, policy: { ...meta.args.policy, ...policy } } as never)
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

    return renderToString(app)
}

describe('Liste „Fällig“', () => {
    it('names every due contact, links to it and marks what goes, before anything ran', async () => {
        const html = await render()

        expect(html).toContain('Leon Fischer')
        expect(html).toContain('href="/kontakte/k-1"')
        expect(html).toContain(de.settings.retentionMarkName)
        expect(html).not.toContain('[gelöscht]')
    })

    it('marks no name when the name stays', async () => {
        const html = await render({ name: false })

        expect(html).toContain('href="/kontakte/k-1"')
        expect(html).not.toContain(de.settings.retentionMarkName)
    })
})
