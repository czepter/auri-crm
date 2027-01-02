import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Invoice from './Invoice.vue'

vi.mock('@inertiajs/vue3', async () => await import('../../../../../.storybook/inertia'))

describe('invoice behind a mail link', () => {
  it('offers its own documents and no way into the project', async () => {
    const app = createSSRApp(Invoice, {
      contact: { name: 'Elena Weber' },
      showSwitcher: false,
      project: null,
      invoice: {
        id: 'i-1',
        number: 'RE-2026-1',
        status: 'open',
        statusLabel: 'Offen',
        hasDocument: true,
        creditNotes: [{ id: 'c-1', number: 'GS-1', amount: 100, issuedOn: '2026-12-01', hasDocument: true }],
        title: 'Rechnung',
        recipient: [],
        metaRows: [],
        lines: [{ title: 'Reportage', quantity: '1', unitPrice: '', discount: '', total: '1.000,00 €', vatRate: '' }],
        deposits: [{ title: 'Anzahlungen', number: '', date: '', net: '', vat: '', gross: '300,00 €' }],
        summaryRows: [],
        paymentLines: [],
      },
      payInstallmentId: null,
      linkedBase: '/link/l-1/rechnung',
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    const html = await renderToString(app)

    expect(html).toContain('Abzüglich Anzahlungen')
    expect(html).not.toContain('Rechnung  vom')
    expect(html).toContain('href="/link/l-1/rechnung/pdf"')
    expect(html).toContain('href="/link/l-1/rechnung/gutschrift/c-1"')
    expect(html).not.toContain('/projekte/')
  })
})
