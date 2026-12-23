// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import de from '../../../locales/de.json'
import QuoteActions from './QuoteActions.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))

describe('QuoteActions split button', () => {
  it.each([
    ['download', de.quotes.moreDownloads],
    ['copy_link', de.quotes.moreActions],
  ])('names the menu after %s', (lastQuoteAction, name) => {
    setPage({ auth: { user: { lastQuoteAction }, can: [] } })
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(QuoteActions, { projectId: 'p1', canManageQuotes: false, quote: { id: 'q1', status: 'sent' } as App.Quotes.Data.QuoteData }),
    })
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    expect(root.querySelector('[role="group"] > :last-child')?.getAttribute('aria-label')).toBe(name)

    app.unmount()
  })
})
