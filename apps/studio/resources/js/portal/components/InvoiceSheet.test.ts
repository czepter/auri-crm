// @vitest-environment happy-dom
import { expect, it } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import InvoiceSheet, { type InvoicePage } from './InvoiceSheet.vue'

const page: InvoicePage = {
  metaRows: [],
  description: '',
  totalGross: '1.190,00 €',
  gross: '933,00 €',
  smallBusiness: false,
  showVatRates: false,
  depositsVat: null,
  summaryRows: [['Gesamtbetrag', '933,00 €', true]],
  lines: [{ title: 'Reportage', quantity: '1', unitPrice: '', discount: '', total: '1.000,00 €', vatRate: '' }],
  deposits: [],
  vatNote: '',
  paymentLines: [],
  intro: '',
  outro: '',
}

const render = (invoice: InvoicePage) =>
  renderToString(createSSRApp(InvoiceSheet, { invoice }).use(createI18n({ legacy: false, locale: 'de', messages: { de } })))

it('shows the deviation from the quote after its total', async () => {
  const html = await render({ ...page, deviation: '+100,00 €' })

  expect(html.indexOf('+100,00 €')).toBeGreaterThan(html.indexOf('1.190,00 €'))
  expect(html).toContain('Abweichung vom Angebot')
})

it('has no row without one', async () => {
  expect(await render({ ...page, deviation: '' })).not.toContain('Abweichung')
})

it('renders transfer lines wrappable for narrow screens', async () => {
  const html = await render({
    ...page,
    paymentLines: ['Nach Ablauf des Zahlungsziels tritt Verzug ein (§ 286 Abs. 2 Nr. 1 BGB).', 'IBAN DE89 3704 0044 0532 0130 00'],
  })

  const transfer = html.slice(html.indexOf('Überweisen'))
  expect(transfer).toContain('[overflow-wrap:anywhere]')
  expect(transfer).not.toContain('whitespace-nowrap')
})

it('renders deposit tax detail, davon USt and Restbetrag in PDF order on a standard final invoice', async () => {
  const html = await render({
    ...page,
    deviation: '+100,00 €',
    deposits: [
      { title: 'Anzahlung', number: 'RE-2026-001', date: '01.08.2026', net: '300,00 €', vat: '57,00 €', gross: '357,00 €' },
    ],
    depositsVat: '−57,00 €',
    gross: '933,00 €',
    summaryRows: [
      ['Netto', '784,03 €', false],
      ['Umsatzsteuer 19 %', '148,97 €', false],
      ['Gesamtbetrag', '933,00 €', true],
    ],
  })

  expect(html).toContain('Rechnung RE-2026-001 vom 01.08.2026 · netto 300,00 € · USt 57,00 €')
  expect(html).toContain('davon USt')
  expect(html).toContain('−57,00 €')
  expect(html).toContain('Restbetrag')
  expect(html.indexOf('Abweichung vom Angebot')).toBeLessThan(html.indexOf('Abzüglich Anzahlung'))
  expect(html.indexOf('Abzüglich Anzahlung')).toBeLessThan(html.indexOf('davon USt'))
  expect(html.indexOf('davon USt')).toBeLessThan(html.indexOf('Restbetrag'))
  expect(html.indexOf('Restbetrag')).toBeLessThan(html.indexOf('Umsatzsteuer 19 %'))
})

it('hides deposit VAT breakdown and davon USt under § 19 smallBusiness and wraps vatNote without whitespace-nowrap', async () => {
  const note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.'
  const html = await render({
    ...page,
    smallBusiness: true,
    deposits: [
      { title: 'Anzahlung', number: 'RE-2026-001', date: '01.08.2026', net: '300,00 €', vat: '0,00 €', gross: '300,00 €' },
    ],
    depositsVat: null,
    gross: '700,00 €',
    summaryRows: [['Gesamtbetrag', '700,00 €', true]],
    vatNote: note,
  })

  expect(html).toContain('Rechnung RE-2026-001 vom 01.08.2026')
  expect(html).not.toContain('netto 300,00 €')
  expect(html).not.toContain('davon USt')
  expect(html).toContain('Restbetrag')
  expect(html).toContain('700,00 €')

  const vatRowMatch = html.match(/<tr[^>]*>\s*<td[^>]*colspan="2"[^>]*>Gemäß § 19 UStG[^<]*<\/td>\s*<\/tr>/)
  expect(vatRowMatch).not.toBeNull()
  expect(vatRowMatch![0]).not.toContain('whitespace-nowrap')
  expect(vatRowMatch![0]).not.toContain('text-right')
  expect(vatRowMatch![0]).toContain('[overflow-wrap:anywhere]')
})

it('renders line discount and vatRate on mixed-VAT invoices even when unitPrice is empty', async () => {
  const html = await render({
    ...page,
    showVatRates: true,
    lines: [
      { title: 'Reportage', quantity: '1', unitPrice: '', discount: '−100,00 €', total: '900,00 €', vatRate: '19 %' },
      { title: 'Fotobuch', quantity: '1', unitPrice: '500,00 €', discount: '', total: '500,00 €', vatRate: '7 %' },
    ],
  })

  expect(html).toContain('Rabatt −100,00 € · 19 %')
  expect(html).toContain('1 × 500,00 € · 7 %')

  const singleRateHtml = await render({
    ...page,
    showVatRates: false,
    lines: [
      { title: 'Reportage', quantity: '1', unitPrice: '', discount: '−100,00 €', total: '900,00 €', vatRate: '19 %' },
    ],
  })

  expect(singleRateHtml).toContain('Rabatt −100,00 €')
  expect(singleRateHtml).not.toContain('19 %')
})

it('keeps metaRows values wrappable without whitespace-nowrap', async () => {
  const html = await render({
    ...page,
    metaRows: [['Rechnungsnummer', 'RE-2026-SEHR-LANGE-NUMMER-0001']],
  })

  const metaTable = html.slice(html.indexOf('<table'), html.indexOf('</table>') + 8)
  expect(metaTable).not.toContain('whitespace-nowrap')
  expect(metaTable).toContain('[overflow-wrap:anywhere]')
  expect(metaTable).toContain('pr-4')
})
