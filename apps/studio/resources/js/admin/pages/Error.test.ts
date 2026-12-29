// @vitest-environment happy-dom
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import { expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '@/locales/de.json'
import ErrorPage from './Error.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../.storybook/inertia'))
vi.mock('@/admin/layouts/AdminLayout.vue', () => ({
  default: { template: '<div data-admin-layout><slot /></div>' },
}))

function mountError(props: { status: number; forbidden?: boolean; area?: string | null }, url = '/einstellungen') {
  setPage({}, url)
  const app = createApp(ErrorPage, props)
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  const root = document.createElement('div')
  app.mount(root)
  return root
}

it('renders the Board 04 no-permission state without editable controls for settings (818-D3)', () => {
  const root = mountError({ status: 404, forbidden: true, area: 'settings' }, '/einstellungen/zahlung')

  expect(root.textContent).toContain('Keine Berechtigung')
  expect(root.textContent).toContain('Einstellungen')
  expect(root.textContent).toContain('Bitte die Studioleitung, dir das Recht zu geben.')
  expect(root.querySelector('form')).toBeNull()
  expect(root.querySelector('input, select, textarea')).toBeNull()
  expect(root.querySelector('a[href="/"]')).not.toBeNull()
})

it('renders the Board 04 no-permission state for team', () => {
  const root = mountError({ status: 403, forbidden: true, area: 'team' }, '/team')

  expect(root.textContent).toContain('Keine Berechtigung')
  expect(root.textContent).toContain('Team')
  expect(root.querySelector('form')).toBeNull()
})

it('renders not-found state when forbidden is false', () => {
  const root = mountError({ status: 404, forbidden: false, area: null }, '/einstellungen/gibts-nicht')

  expect(root.textContent).not.toContain('Keine Berechtigung')
  expect(root.querySelector('a[href="/"]')).not.toBeNull()
})
