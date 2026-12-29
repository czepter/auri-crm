// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

const deleteSpy = vi.hoisted(() => vi.fn())
const pageState = vi.hoisted(() => ({
  url: '/rechnungen/in-1',
  props: {
    auth: { user: { name: 'Team Nordlicht' }, can: [] },
    nav: {},
    brand: 'Atelier Nordlicht',
    recent: [],
    studioTimezone: 'Europe/Berlin',
  },
}))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    usePage: () => pageState,
    router: {
      ...inertia.router,
      delete: deleteSpy,
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  deleteSpy.mockReset()
  vi.unstubAllGlobals()
})

describe('AURIC-816 Recheck UI', () => {
  it('H2-UI: renders per-rate undo buttons on multi-rate invoice and never calls DELETE /rechnungen/{id}/zahlung', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, text: async () => '' }))
    const base = meta.args!.invoice!
    const multiRate = {
      ...base,
      undoablePaymentId: null,
      // @ts-expect-error undoablePayments added in fix commit
      undoablePayments: [
        { id: 'ra-1', label: 'Anzahlung', paidAmount: 10_000, paidOn: '2026-06-01' },
        { id: 'ra-2', label: 'Restbetrag', paidAmount: 5_000, paidOn: '2026-08-20' },
      ],
      row: {
        ...base.row,
        status: 'partial',
        statusLabel: 'Teilzahlung',
        amount: 30_000,
        paidAmount: 15_000,
        openAmount: 15_000,
        openInstallments: [{ id: 'ra-2', remaining: 15_000 }],
      },
    }

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(Show, { invoice: multiRate, hasCreditNoteDraft: false }),
    })
    app.config.globalProperties.$page = pageState as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await nextTick()

    const undoButtons = [...root.querySelectorAll('button')].filter((b) => b.textContent?.includes('Rückgängig'))
    expect(undoButtons).toHaveLength(2)

    const rate2Undo = undoButtons.find((b) => b.textContent?.includes('Restbetrag'))
    expect(rate2Undo).toBeTruthy()
    rate2Undo!.click()

    expect(deleteSpy).toHaveBeenCalledTimes(1)
    expect(deleteSpy).toHaveBeenCalledWith('/raten/ra-2/bezahlt', { preserveScroll: true })

    app.unmount()
  })
})
