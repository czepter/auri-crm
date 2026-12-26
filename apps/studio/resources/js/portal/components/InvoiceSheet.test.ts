// @vitest-environment happy-dom
import { expect, it } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import InvoiceSheet, { type InvoicePage } from './InvoiceSheet.vue'

const page: InvoicePage = {
  metaRows: [], description: '', totalGross: '1.190,00 €', summaryRows: [['Gesamtbetrag', '933,00 €', true]],
  lines: [{ title: 'Reportage', quantity: '1', unitPrice: '', discount: '', total: '1.000,00 €', vatRate: '' }],
  deposits: [], vatNote: '', paymentLines: [], intro: '', outro: '',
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
