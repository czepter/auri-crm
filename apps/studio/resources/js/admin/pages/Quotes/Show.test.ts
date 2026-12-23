// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { router, setPage, usePage } from '../../../../../.storybook/inertia'
import de from '../../../locales/de.json'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { render(this: { $slots: { default: () => unknown } }) { return this.$slots.default() } } }))
vi.mock('@/admin/components/quote/LetterField.vue', () => ({ default: { render: () => null } }))

describe('Quotes/Show save error', () => {
  it('leaves the preview and focuses the invalid field', async () => {
    vi.useFakeTimers()
    router.patch = ((_url: string, _data: unknown, options: { onError: (errors: Record<string, string>) => void }) =>
      options.onError({ 'stages.0.label': 'Fehlt' })) as never
    setPage({ auth: { user: {}, can: [] } })

    const quote = {
      id: 'q1', status: 'draft', statusLabel: 'Entwurf', pricingMode: 'classic', items: [], showcaseCount: 0,
      paymentStages: [{ percent: 100, label: 'Anzahlung', minimum: 0 }],
    }
    const root = document.body.appendChild(document.createElement('div'))
    const app = createApp({
      render: () => h(Show, {
        projectId: 'p1', projectName: 'Hochzeit', canManageQuotes: true, quotes: [quote] as never,
        packages: [], catalogItems: [], contacts: [], vatSettings: { mode: 'small_business', rate: 0, note: null } as never,
      } as never),
    })
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    const button = (text: string) => [...root.querySelectorAll('button')].find((entry) => entry.textContent?.trim() === text)
    const label = root.querySelector<HTMLInputElement>(`input[aria-label="${de.quotes.stageLabel}"]`)!

    label.dispatchEvent(new Event('blur'))
    await vi.advanceTimersByTimeAsync(600)
    expect(button(de.common.showError)).toBeUndefined()

    root.querySelector<HTMLInputElement>(`input[aria-label="${de.common.preview}"]`)!.click()
    await nextTick()
    button(de.common.showError)!.click()
    await vi.advanceTimersByTimeAsync(0)

    expect(button(de.common.showError)).toBeUndefined()
    expect(document.activeElement).toBe(label)
    expect(label.getAttribute('aria-invalid')).toBe('true')

    app.unmount()
    vi.useRealTimers()
  })
})
