// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import AdminLayout from './AdminLayout.vue'

const page = vi.hoisted(() => ({ url: '/rechnungen', props: { flash: { status: 'Rechnung R-7 gelöscht' }, auth: { user: null, can: [] }, nav: {} } }))
vi.mock('@inertiajs/vue3', () => ({
  usePage: () => page,
  router: { on: () => () => {} },
  Link: { template: '<a><slot /></a>' },
}))

describe('AdminLayout', () => {
  it('toasts the flash it is mounted with', async () => {
    const app = createApp(AdminLayout, { active: 'rechnungen' })
    app.config.globalProperties.$page = page as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(document.body.appendChild(document.createElement('div')))

    await vi.waitFor(() => expect(document.body.textContent).toContain('Rechnung R-7 gelöscht'))
    app.unmount()
  })
})
