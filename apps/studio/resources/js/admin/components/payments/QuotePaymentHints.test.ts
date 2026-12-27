// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import QuotePaymentHints from './QuotePaymentHints.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return { ...inertia, router: { ...inertia.router, post: (url: string) => post(url) } }
})

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

const offer = (id: string, number: string, gross: number, invoiced = false, billed = 0, open = gross) => ({ id, number, gross, invoiced, billed, open })
const hint = (quoteId: string | null, extra = {}) => ({ quoteId, number: quoteId && 'AN-2', amount: quoteId ? 53_500 : null, timeByHand: false, ...extra })

async function mount(plan: Record<string, unknown>) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(QuotePaymentHints, {
      plan: { settledOn: null, installments: [{ id: 'r-1', label: 'Anzahlung', amount: 35_700 }], ...plan } as never,
      projectId: 'p-7',
      canManage: true,
    }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await settle()
  return root
}

const button = (label: string, within: ParentNode = document) => [...within.querySelectorAll('button')].find((el) => el.textContent?.trim() === label)!
const click = async (el: HTMLElement) => {
  el.click()
  await settle()
}

it('names the quote without rates and adds them', async () => {
  const root = await mount({ hints: [hint('q-2')], offers: [offer('q-2', 'AN-2', 53_500)] })

  expect(root.textContent).toContain('Für Angebot AN-2 über 535,00\u00a0€ gibt es noch keine Raten.')

  await click(button('Raten anlegen', root))

  expect(post).toHaveBeenCalledWith('/auftraege/p-7/angebote/q-2/raten')
})

it('asks first when positions are already billed and names billed and open amounts', async () => {
  const root = await mount({ hints: [hint('q-2', { amount: 21_400 })], offers: [offer('q-2', 'AN-2', 53_500, true, 32_100, 21_400)] })

  expect(root.textContent).toContain('Für Angebot AN-2 über 214,00\u00a0€ gibt es noch keine Raten.')

  await click(button('Raten anlegen', root))

  expect(post).not.toHaveBeenCalled()
  const dialog = document.querySelector<HTMLElement>('[role="alertdialog"]')!
  expect(dialog.textContent).toContain('Aus Angebot AN-2 sind 321,00\u00a0€ schon berechnet. Die Raten planen nur die offenen 214,00\u00a0€ ein.')

  await click(button('Raten anlegen', dialog))

  expect(post).toHaveBeenCalledWith('/auftraege/p-7/angebote/q-2/raten')
})

it('waits for a choice between several quotes', async () => {
  const root = await mount({ hints: [hint(null)], offers: [offer('q-1', 'AN-1', 119_000), offer('q-2', 'AN-2', 53_500)] })

  await click(button('Raten anlegen', root))
  const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')!

  expect(dialog().querySelectorAll('[role="radio"][aria-checked="true"]')).toHaveLength(0)
  expect(dialog().textContent).toContain('Anzahlung')
  expect(button('Raten anlegen', dialog()).disabled).toBe(true)

  await click(button('Abbrechen', dialog()))
  expect(post).not.toHaveBeenCalled()

  await click(button('Raten anlegen', root))
  await click(dialog().querySelectorAll<HTMLElement>('[role="radio"]')[1])
  await click(button('Raten anlegen', dialog()))

  expect(post).toHaveBeenCalledWith('/auftraege/p-7/angebote/q-2/raten')
})

it('leaves only Nicht nötig on a settled plan', async () => {
  const root = await mount({ settledOn: '2026-08-01', hints: [hint(null, { timeByHand: true })], offers: [] })

  expect(root.textContent).toContain('der Zahlungsplan ist schon abgeschlossen. Auri weiß nicht, zu welchem Angebot er gehört.')
  expect(root.textContent).toContain('Den Zeitpreis ergänzt du dort von Hand.')
  expect(button('Raten anlegen', root)).toBeUndefined()

  await click(button('Nicht nötig', root))

  expect(post).toHaveBeenCalledWith('/auftraege/p-7/zahlungen/nicht-noetig')
})
