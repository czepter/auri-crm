// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

const patch = vi.hoisted(() => vi.fn())

vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response('', { status: 200 }))))

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  inertia.setPage({
    auth: { user: { name: 'Team Nordlicht' }, can: [] },
    nav: {},
    brand: 'Atelier Nordlicht',
    recent: [],
  }, '/rechnungen/in-5')

  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data)
      return Object.assign(form, {
        patch: (url: string, options: { onSuccess?: () => void } = {}) => {
          patch(url, form.data())
          options.onSuccess?.()
        },
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  patch.mockClear()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

async function mountShow(editableTicks: App.Payments.Data.InvoiceDetailData['editableTicks'], status: 'paid' | 'cancelled' = 'paid') {
  const base = meta.args!.invoice!
  const root = document.createElement('div')
  document.body.append(root)

  const app = createApp({
    render: () => h(Show, {
      hasCreditNoteDraft: false,
      invoice: {
        ...base,
        editableTicks,
        row: {
          ...base.row,
          status,
          statusLabel: status === 'cancelled' ? 'Storniert' : 'Bezahlt',
          paidAmount: status === 'cancelled' ? 0 : base.row.amount,
          openAmount: 0,
          openInstallments: [],
        },
      },
    }),
  })
  app.config.globalProperties.$page = { url: '/rechnungen/in-5', props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)

  await settle()
  return root
}

describe('Rechnung Detail editableTicks', () => {
  it('renders a plain Datum ändern trigger for a single dated tick', async () => {
    const root = await mountShow([{ id: 'ra-1', label: 'Anzahlung', paidOn: '2026-08-05' }])
    const triggers = [...root.querySelectorAll('button')].filter((button) => button.textContent?.includes('Datum ändern'))

    expect(triggers.map((button) => button.textContent?.trim())).toEqual(['Datum ändern'])
  })

  it('renders one dialog per dated tick on a Sammelrechnung with each rate prefilled and patching its own endpoint', async () => {
    const root = await mountShow([
      { id: 'ra-1', label: 'Anzahlung', paidOn: '2026-08-04' },
      { id: 'ra-2', label: '2. Rate', paidOn: '2026-08-08' },
    ])
    const triggers = [...root.querySelectorAll('button')].filter((button) => button.textContent?.includes('Datum ändern'))

    expect(triggers.map((button) => button.textContent?.trim())).toEqual([
      'Anzahlung: Datum ändern',
      '2. Rate: Datum ändern',
    ])

    for (const [index, expected] of [
      { id: 'ra-1', german: '04.08.2026', iso: '2026-08-04' },
      { id: 'ra-2', german: '08.08.2026', iso: '2026-08-08' },
    ].entries()) {
      triggers[index]!.click()
      await settle()

      const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
      const input = dialog.querySelector<HTMLInputElement>('input')!
      expect(input.value).toBe(expected.german)

      dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      await settle()

      expect(patch).toHaveBeenLastCalledWith(`/raten/${expected.id}/eingang`, { paid_on: expected.iso, expected_paid_on: expected.iso })
    }
  })

  it('hides Datum ändern when editableTicks is empty', async () => {
    const root = await mountShow([], 'cancelled')
    const triggers = [...root.querySelectorAll('button')].filter((button) => button.textContent?.includes('Datum ändern'))

    expect(triggers).toEqual([])
  })
})
