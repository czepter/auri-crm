// @vitest-environment happy-dom
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '@/locales/de.json'
import Error from './Error.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../.storybook/inertia'))
vi.mock('@/portal/components/PortalHeader.vue', () => ({ default: { render: () => null } }))
vi.mock('@/portal/components/PortalFooter.vue', () => ({ default: { render: () => null } }))
vi.mock('@/portal/components/PortalShell.vue', () => ({ default: { render(this: { $slots: { default: () => unknown } }) { return this.$slots.default() } } }))

function render(url: string) {
    setPage({}, url)
    const app = createApp(Error, { status: 404 })
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const root = document.createElement('div')
    app.mount(root)

    return root
}

it.each(['/angebot/abc/teilen', '/fragebogen/abc'])('calls %s an invalid link without a way to booking', (url) => {
    const root = render(url)

    expect(root.textContent).toContain(de.portal.shareLinkInvalid)
    expect(root.textContent).toContain(de.portal.shareLinkNew)
    expect(root.querySelector('a')).toBeNull()
})

it('keeps the booking button on a portal project page', () => {
    const root = render('/projekte/abc/angebot')

    expect(root.textContent).toContain(de.portal.notFoundQuote)
    expect(root.querySelector('a')).not.toBeNull()
})
