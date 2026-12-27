// @vitest-environment happy-dom
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '@/locales/de.json'
import DeepLinkExpired from './DeepLinkExpired.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../.storybook/inertia'))
vi.mock('@/portal/components/PortalHeader.vue', () => ({ default: { render: () => null } }))
vi.mock('@/portal/components/PortalFooter.vue', () => ({ default: { render: () => null } }))
vi.mock('@/portal/components/PortalShell.vue', () => ({ default: { render(this: { $slots: { default: () => unknown } }) { return this.$slots.default() } } }))

function render(props: { maskedEmail: string | null; address: 'du' | 'sie' | 'ihr' | null }, status: string | null = null) {
  setPage({ flash: { status } }, '/link/abgelaufen')
  const app = createApp(DeepLinkExpired, props)
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  const root = document.createElement('div')
  app.mount(root)

  return root
}

it('shows the renewal message and button for an expired link', () => {
  const root = render({ maskedEmail: 'an…@beispiel.de', address: 'sie' })

  expect(root.textContent).toContain('Dieser Link ist abgelaufen. Wir schicken Ihnen einen neuen an an…@beispiel.de.')
  expect(root.querySelector('p')?.className).toContain('break-words')
  expect(root.querySelector('button')?.textContent?.trim()).toBe(de.portal.renewLink)
})

it('shows the dead-link notice and sign-in button when not renewable', () => {
  const root = render({ maskedEmail: null, address: null })

  expect(root.textContent).toContain(de.portal.linkGone)
  expect(root.querySelector('a')?.getAttribute('href')).toBe('/anmelden')
})

it('shows the flash status after requesting a new link', () => {
  const root = render({ maskedEmail: 'an…@beispiel.de', address: 'du' }, 'Der neue Link ist unterwegs.')

  expect(root.textContent).toContain('Der neue Link ist unterwegs.')
  expect(root.querySelector('form')).toBeNull()
})
