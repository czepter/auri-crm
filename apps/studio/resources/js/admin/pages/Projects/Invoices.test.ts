// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import ProjectsInvoices from './Invoices.vue'
import meta from './Invoices.stories'

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  inertia.setPage({
    auth: { user: { name: 'Team Nordlicht' }, can: [] },
    nav: {},
    brand: 'Atelier Nordlicht',
    recent: [],
  }, '/auftraege/case-1/rechnungen')

  return inertia
})

afterEach(() => {
  document.body.innerHTML = ''
})

describe('Projects/Invoices credit note refund subline (Fund 6)', () => {
  it('shows Erstattung subline when 0 < refundAmount < amount and omits it at 0', async () => {
    const baseInvoice = meta.args!.invoices![0]
    const invoices: App.Payments.Data.InvoiceRowData[] = [
      {
        ...baseInvoice,
        id: 'inv-storno',
        number: 'RE-2026-99',
        creditNotes: [
          {
            id: 'cn-partial-refund',
            number: 'GS-2026-10',
            amount: 42_000,
            refundAmount: 12_000,
            issuedOn: '2026-12-30',
            reason: 'Auftragsstorno',
            hasDocument: true,
            imported: false,
            fileName: null,
            stripeRefundSkippedAt: null,
            stripeRefundSkippedByName: null,
          },
          {
            id: 'cn-zero-refund',
            number: 'GS-2026-11',
            amount: 30_000,
            refundAmount: 0,
            issuedOn: '2026-12-30',
            reason: 'Offener Anteil storniert',
            hasDocument: true,
            imported: false,
            fileName: null,
            stripeRefundSkippedAt: null,
            stripeRefundSkippedByName: null,
          },
        ],
      },
    ]

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(ProjectsInvoices, {
        header: meta.args!.header!,
        invoices,
      }),
    })
    app.config.globalProperties.$page = { url: '/auftraege/case-1/rechnungen', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await nextTick()

    const rows = [...root.querySelectorAll('tbody tr')]
    expect(rows[1].textContent).toContain('Erstattung 120,00')
    expect(rows[2].textContent).not.toContain('Erstattung')
    app.unmount()
  })
})
