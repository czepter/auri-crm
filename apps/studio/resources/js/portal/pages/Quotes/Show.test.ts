// @vitest-environment happy-dom
import { createApp, h, nextTick, shallowRef } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import de from '../../../locales/de.json'
import Show from './Show.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const stub = await import('../../../../../.storybook/inertia')

  return { ...stub, useForm: (data: Record<string, unknown>) => Object.assign(stub.useForm(data), { post }) }
})

function mount(acceptUrl?: string, overrides: Record<string, unknown> = {}) {
  setPage({ portalQuoteLegal: { agb: '/agb' } })
  const quote = {
    id: 'q1',
    pricingMode: 'fixed',
    hourlyRate: null,
    status: 'sent',
    statusLabel: 'Gesendet',
    number: null,
    validUntil: null,
    total: 100000,
    discountAmount: 0,
    net: 100000,
    vatMode: null,
    vatRate: null,
    vatNote: null,
    vatAmount: null,
    vatLines: [],
    items: [{ id: 'i1', title: 'Reportage', description: null, isIncluded: false, netTotal: 100000, selectable: false, selected: false }],
    intro: null,
    outro: null,
    paymentStages: [],
    expired: false,
    acceptedAt: null,
    acceptance: null,
    ...overrides,
  }
  const current = shallowRef<Record<string, unknown>>(quote)
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({
    render: () => h(Show, { contact: { name: 'Anna' }, showSwitcher: false, project: { id: 'p1', name: 'P' }, canAccept: true, quote: current.value as never, acceptUrl }),
  })
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)

  return Object.assign(root, { update: (next: Record<string, unknown>) => (current.value = { ...quote, ...next }) })
}

const signature = (root: Element) => root.querySelector<HTMLInputElement>('input[autocomplete="name"]')!
const terms = (root: Element) => root.querySelector<HTMLElement>('#quote-terms')!
const button = (root: Element) => [...root.querySelectorAll<HTMLButtonElement>('button')].find((node) => node.textContent!.includes('Angebot annehmen'))!
const described = (root: Element, control: Element) => root.querySelector(`[id="${control.getAttribute('aria-describedby')}"]`)?.textContent

async function sign(root: Element) {
  signature(root).value = 'Anna Meier'
  signature(root).dispatchEvent(new Event('input'))
  await nextTick()
}

async function tick(root: Element) {
  terms(root).click()
  await nextTick()
}

describe.each([
  ['portal', undefined, '/projekte/p1/angebot/annehmen'],
  ['share link', '/a/token/annehmen', '/a/token/annehmen'],
])('Quotes/Show classic accept (%s)', (_, acceptUrl, target) => {
  it('walks to the name when both are missing', async () => {
    post.mockClear()
    const root = mount(acceptUrl)

    expect(button(root).disabled).toBe(false)
    button(root).click()
    await nextTick()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(signature(root))
    expect(signature(root).getAttribute('aria-invalid')).toBe('true')
    expect(described(root, signature(root))).toBe('Bitte gib deinen Vor- und Nachnamen ein.')
    expect(terms(root).getAttribute('aria-invalid')).toBe('true')
    expect(described(root, terms(root))).toBe('Bitte bestätige die Bedingungen.')
    root.remove()
  })

  it('walks to the name when only the name is missing', async () => {
    post.mockClear()
    const root = mount(acceptUrl)
    await tick(root)

    button(root).click()
    await nextTick()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(signature(root))
    expect(described(root, signature(root))).toBe('Bitte gib deinen Vor- und Nachnamen ein.')
    expect(terms(root).hasAttribute('aria-invalid')).toBe(false)
    root.remove()
  })

  it('walks to the terms when only the tick is missing', async () => {
    post.mockClear()
    const root = mount(acceptUrl)
    await sign(root)

    button(root).click()
    await nextTick()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(terms(root))
    expect(described(root, terms(root))).toBe('Bitte bestätige die Bedingungen.')
    expect(signature(root).hasAttribute('aria-invalid')).toBe(false)
    root.remove()
  })

  it('sends a complete acceptance unchanged', async () => {
    post.mockClear()
    const root = mount(acceptUrl)
    await sign(root)
    await tick(root)

    button(root).click()

    expect(root.textContent).not.toContain('Bitte')
    expect(post).toHaveBeenCalledExactlyOnceWith(target, { preserveScroll: true })
    root.remove()
  })
})

const accepted = (acceptance: Record<string, unknown>) => ({
  status: 'accepted',
  acceptedAt: '2026-12-24',
  acceptance: { on: '2026-12-24', address: 'sie', installments: true, openInvoices: 0, paymentsHref: null, justAccepted: false, mailed: false, ...acceptance },
})
const block = (root: Element) => root.querySelector<HTMLElement>('[data-testid="quote-acceptance"]')
const status = (root: Element) => root.querySelector('[role="status"]')!.textContent!.trim()

describe('Quotes/Show acceptance block (AURIC-93)', () => {
  it('moves focus to the block and announces it right after the own acceptance', async () => {
    const root = mount()
    expect(block(root)).toBeNull()
    expect(status(root)).toBe('')

    root.update(accepted({ justAccepted: true, mailed: true }))
    await nextTick()
    await nextTick()

    const text = 'Angebot angenommen am Do., 24.12.2026. Die Bestätigung kommt per E-Mail. Sie müssen jetzt nichts bezahlen: Zu jeder Rate bekommen Sie eine Rechnung.'
    expect(`${block(root)!.querySelector('h2')!.textContent!.trim()} ${block(root)!.querySelector('p')!.textContent!.trim()}`).toBe(text)
    expect(document.activeElement).toBe(block(root))
    expect(status(root).replace(/\s+/g, ' ')).toBe(text)
    root.remove()
  })

  it('keeps the date on a later visit, without focus, announcement or mail sentence', async () => {
    const root = mount(undefined, accepted({}))
    await nextTick()

    expect(block(root)!.textContent).toContain('Angebot angenommen am Do., 24.12.2026.')
    expect(block(root)!.textContent).not.toContain('E-Mail')
    expect(document.activeElement).not.toBe(block(root))
    expect(status(root)).toBe('')
    root.remove()
  })

  it.each([
    ['one invoice in the formal register', { installments: false }, 'Sie müssen jetzt nichts bezahlen: Sie bekommen eine Rechnung.'],
    ['rates in the du register', { address: 'du' }, 'Du musst jetzt nichts bezahlen: Zu jeder Rate bekommst du eine Rechnung.'],
    ['the share link, which knows no invoices', { openInvoices: null, address: 'ihr' }, 'Zu jeder Rate bekommt ihr eine Rechnung.'],
  ])('words the payment for %s', (_, acceptance, line) => {
    const root = mount(undefined, accepted(acceptance))

    expect(block(root)!.querySelector('p')!.textContent!.trim()).toBe(line)
    root.remove()
  })

  it('points to the payments instead of promising nothing is due once an invoice is open', () => {
    const root = mount(undefined, accepted({ openInvoices: 1, paymentsHref: '/projekte/p1/zahlungen' }))

    expect(block(root)!.textContent).not.toContain('nichts bezahlen')
    expect(block(root)!.textContent).toContain('Eine Rechnung ist offen.')
    expect(block(root)!.querySelector('a')!.getAttribute('href')).toBe('/projekte/p1/zahlungen')
    root.remove()
  })
})
