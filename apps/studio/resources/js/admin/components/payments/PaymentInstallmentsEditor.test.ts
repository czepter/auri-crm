// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it } from 'vitest'
import de from '@/locales/de.json'
import { isPriorYear } from '@/admin/lib/dates'
import PaymentInstallmentsEditor from './PaymentInstallmentsEditor.vue'

afterEach(() => {
  document.body.innerHTML = ''
})

it('detects dates in a prior year', () => {
  const today = new Date('2026-08-20T12:00:00')

  expect(isPriorYear('2025-12-31', today)).toBe(true)
  expect(isPriorYear('2026-01-01', today)).toBe(false)
  expect(isPriorYear('', today)).toBe(false)
})

it('shows a prior-year hint on a paid installment date from a previous year', async () => {
  const root = document.createElement('div')
  document.body.append(root)
  const priorYear = `${new Date().getFullYear() - 1}-12-15`
  const currentYear = `${new Date().getFullYear()}-01-15`

  createApp({
    render: () => h(PaymentInstallmentsEditor, {
      modelValue: [
        { id: null, dueOn: currentYear, amount: '500', status: 'paid', paidOn: priorYear, invoiceNumber: null },
        { id: null, dueOn: currentYear, amount: '500', status: 'paid', paidOn: currentYear, invoiceNumber: null },
      ],
    }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await nextTick()

  const hints = [...root.querySelectorAll('[role="status"]')].map((el) => el.textContent?.trim())
  expect(hints).toEqual(['Datum liegt im Vorjahr.'])
})
