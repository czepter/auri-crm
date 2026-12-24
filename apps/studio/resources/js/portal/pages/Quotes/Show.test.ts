// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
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

function mount(acceptUrl?: string) {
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
  }
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({
    render: () => h(Show, { contact: { name: 'Anna' }, showSwitcher: false, project: { id: 'p1', name: 'P' }, canAccept: true, quote, acceptUrl }),
  })
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)

  return root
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
