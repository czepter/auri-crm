import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Show from './Show.vue'
import Index from './Index.vue'
import meta from './Show.stories'

vi.mock('@inertiajs/vue3', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@inertiajs/vue3')>()

  return {
    ...actual,
    usePage: () => ({
      url: '/rechnungen',
      props: {
        auth: { user: { name: 'Team Nordlicht' }, can: [] },
        nav: {},
        brand: 'Atelier Nordlicht',
        recent: [],
      },
    }),
  }
})

vi.stubGlobal('window', { location: new URL('http://localhost/rechnungen') })

async function renderComponent(component: object, props: Record<string, unknown>) {
  const app = createSSRApp(component, props)
  app.config.globalProperties.$page = { url: '/rechnungen', props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

  return renderToString(app)
}

describe('Rechnung Storno bei Rate ohne Eingangsdatum', () => {
  it('hides Storno on Show while an undated tick is present and shows Datum nachtragen', async () => {
    const base = meta.args!.invoice!
    const undated = {
      ...base,
      undatedTickId: 'ra-1',
      row: { ...base.row, status: 'paid', statusLabel: 'Bezahlt', paidAmount: 0, openAmount: 0, openInstallments: [], hasUndatedTick: true },
    }

    const htmlUndated = await renderComponent(Show, { invoice: undated, hasCreditNoteDraft: false })
    expect(htmlUndated).not.toContain('Rechnung stornieren')
    expect(htmlUndated).toContain('Datum nachtragen')

    const htmlOpen = await renderComponent(Show, { invoice: base, hasCreditNoteDraft: false })
    expect(htmlOpen).toContain('Rechnung stornieren')
  })

  it('omits Storno menu on Index when an invoice has an undated tick with paidAmount 0', async () => {
    const row = meta.args!.invoice!.row
    const undatedRow = { ...row, status: 'paid', statusLabel: 'Bezahlt', paidAmount: 0, openAmount: 0, openInstallments: [], hasDocument: false, hasUndatedTick: true }
    const openRow = { ...row, hasDocument: false, hasUndatedTick: false }

    const htmlUndated = await renderComponent(Index, { invoices: [undatedRow], drafts: [], creditNoteDrafts: [], exportYears: [] })
    expect(htmlUndated).not.toContain('aria-label="Weitere Aktionen"')

    const htmlOpen = await renderComponent(Index, { invoices: [openRow], drafts: [], creditNoteDrafts: [], exportYears: [] })
    expect(htmlOpen).toContain('aria-label="Weitere Aktionen"')
  })

  it('hides Storno and Gutschrift for a dated tick without paidAmount and shows Rückgängig instead', async () => {
    const base = meta.args!.invoice!
    const amountless = {
      ...base,
      undatedTickId: null,
      undoablePaymentId: 'ra-1',
      row: { ...base.row, status: 'paid', statusLabel: 'Bezahlt', paidAmount: 0, openAmount: 0, openInstallments: [], hasUndatedTick: false },
    }

    const htmlShow = await renderComponent(Show, { invoice: amountless, hasCreditNoteDraft: false })
    expect(htmlShow).not.toContain('Rechnung stornieren')
    expect(htmlShow).not.toContain('Gutschrift erstellen')
    expect(htmlShow).toContain('Rückgängig')

    const amountlessRow = { ...base.row, status: 'paid', statusLabel: 'Bezahlt', paidAmount: 0, openAmount: 0, openInstallments: [], hasDocument: false, hasUndatedTick: false }
    const htmlIndex = await renderComponent(Index, { invoices: [amountlessRow], drafts: [], creditNoteDrafts: [], exportYears: [] })
    expect(htmlIndex).not.toContain('aria-label="Weitere Aktionen"')
  })

  it('hides Storno on Show and Index for a multi-rate open invoice carrying a dated amountless paid rate', async () => {
    const base = meta.args!.invoice!
    const multiRateRow = {
      ...base.row,
      status: 'open',
      statusLabel: 'Offen',
      paidAmount: 0,
      hasDocument: false,
      hasUndatedTick: false,
      hasPaidInstallment: true,
    }
    const multiRate = { ...base, undatedTickId: null, row: multiRateRow }

    const htmlShow = await renderComponent(Show, { invoice: multiRate, hasCreditNoteDraft: false })
    expect(htmlShow).not.toContain('Rechnung stornieren')

    const multiRateIndexRow = { ...multiRateRow, openInstallments: [] }
    const htmlIndex = await renderComponent(Index, { invoices: [multiRateIndexRow], drafts: [], creditNoteDrafts: [], exportYears: [] })
    expect(htmlIndex).not.toContain('aria-label="Weitere Aktionen"')

    const cancellableIndexRow = { ...multiRateIndexRow, hasPaidInstallment: false }
    const htmlCancellable = await renderComponent(Index, { invoices: [cancellableIndexRow], drafts: [], creditNoteDrafts: [], exportYears: [] })
    expect(htmlCancellable).toContain('aria-label="Weitere Aktionen"')
  })

  it('counts paid legacy ticks with paidAmount 0 in the Index paidTotal KPI', async () => {
    const base = meta.args!.invoice!
    const year = new Date().getFullYear()
    const legacyPaidRow = {
      ...base.row,
      issuedOn: `${year}-05-10`,
      amount: 40_000,
      paidAmount: 0,
      openAmount: 0,
      status: 'paid',
      statusLabel: 'Bezahlt',
      openInstallments: [],
      hasUndatedTick: true,
      hasPaidInstallment: true,
    }
    const html = await renderComponent(Index, { invoices: [legacyPaidRow], drafts: [], creditNoteDrafts: [], exportYears: [] })
    expect(html).toContain('400,00\u00A0€')
  })
})
