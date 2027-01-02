// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import meta from './Show.stories'
import Show from './Show.vue'

vi.mock('@inertiajs/vue3', async () => await import('../../../../../.storybook/inertia'))
vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))

afterEach(() => {
  document.body.innerHTML = ''
})

describe('Projects/Show payment summary (3c-1)', () => {
  it('renders server-computed paidTotal and paidShare instead of total - openTotal so credited receivables are not shown as paid', async () => {
    const baseArgs = meta.args as Record<string, unknown>
    const baseHeader = baseArgs.header as App.Crm.Screens.CaseHeaderData
    const basePlan = baseHeader.paymentPlan!

    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(Show, {
        ...baseArgs,
        header: {
          ...baseHeader,
          paymentPlan: {
            ...basePlan,
            total: 50_000,
            openTotal: 0,
            paidTotal: 20_000,
            paidShare: 40,
            installments: [
              {
                ...basePlan.installments[0],
                amount: 50_000,
                paidAmount: 20_000,
                remaining: 0,
                status: 'credited',
                statusLabel: 'Gutgeschrieben',
              },
            ],
          },
        },
      } as never),
    })

    app.config.globalProperties.$page = { url: '/projekte/cs-1', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await nextTick()

    expect(root.textContent).toContain('200')
    expect(root.textContent).not.toContain('500 € von 500 € bezahlt')
    expect(root.querySelector('[aria-label="40 %"]')).not.toBeNull()
    app.unmount()
  })

  it('Fund 4: renders Show.stories default fixture with paid 1.410 € (30 %) instead of 0 € / 0 %', async () => {
    const baseArgs = meta.args as Record<string, unknown>
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(Show, baseArgs as never),
    })

    app.config.globalProperties.$page = { url: '/projekte/cs-1', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await nextTick()

    expect(root.textContent).toContain('1.410')
    expect(root.querySelector('[aria-label="30 %"]')).not.toBeNull()
    expect(root.querySelector('[aria-label="0 %"]')).toBeNull()
    app.unmount()
  })
})
