// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '../../locales/de.json'
import QuoteSlider from './QuoteSlider.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../.storybook/inertia'))

function mount(hasImage = false, overrides: Record<string, unknown> = {}, acceptedAt: string | null = null) {
  setPage({})
  const quote = {
    status: 'sent',
    pricingMode: 'choice',
    hourlyRate: null,
    hours: null,
    validUntil: null,
    discountType: null,
    discountValue: null,
    discountHidden: false,
    showcaseCount: 0,
    paymentStages: [],
    items: [{ id: 'album', title: 'Album', netTotal: 40000, selectable: true, selected: false, isIncluded: false, hasImage }],
    ...overrides,
  } as unknown as App.Quotes.Data.QuoteData
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({
    render: () => h(QuoteSlider, { project: { id: 'p1', name: 'P' }, quote, canAccept: false, expired: false, acceptedAt }),
  })
  app.config.globalProperties.$page = usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)

  return root
}

describe('QuoteSlider without an hourly rate', () => {
  it('has no hours and adds a ticked block to the total', async () => {
    const root = mount()
    const box = root.querySelector('[role="checkbox"]')!

    expect(root.querySelector('input[type="range"]')).toBeNull()
    expect(root.textContent).not.toContain('je Stunde')
    expect(box.getAttribute('aria-checked')).toBe('false')
    expect(root.querySelector('aside')!.textContent).not.toContain('400,00')

    root.querySelector('label')!.click()
    await nextTick()

    expect(box.getAttribute('aria-checked')).toBe('true')
    expect(root.querySelector('aside')!.textContent).toContain('400,00')
  })

  it('lists blocks without images and shows cards once one has an image', () => {
    const list = mount()
    const cards = mount(true)

    expect(list.querySelector('.sm\\:grid-cols-2')).toBeNull()
    expect(cards.querySelector('.sm\\:grid-cols-2 img')).not.toBeNull()
  })
})

const wedding = { id: 'standesamt', title: 'Standesamt', netTotal: 59000, selectable: false, selected: false, isIncluded: false, hasImage: false }
const covered = (root: Element) => root.querySelector('[data-testid="covered"]')

describe('QuoteSlider fixed positions', () => {
  it.each([
    ['sent', null],
    ['accepted', '2026-12-23'],
  ])('lists them with their price when %s', (status, acceptedAt) => {
    const root = mount(false, { status, items: [wedding] }, acceptedAt)

    expect(covered(root)!.textContent).toContain('Standesamt')
    expect(covered(root)!.textContent).toContain('590,00')
    expect(root.textContent!.split('Standesamt')).toHaveLength(2)
    for (let node = covered(root); node && node !== root; node = node.parentElement) {
      expect([...node.classList].filter((name) => /(^|:)hidden$/.test(name))).toEqual([])
    }
    if (acceptedAt) expect(root.textContent).toContain('23.12.2026')
  })

  it('spreads a hidden discount into the listed price', () => {
    const root = mount(false, {
      discountType: 'percentage',
      discountValue: 1000,
      discountHidden: true,
      items: [wedding],
    })

    expect(covered(root)!.textContent).toContain('531,00')
    expect(covered(root)!.textContent).not.toContain('590,00')
  })

  it('keeps hours and time price on an accepted timed quote', () => {
    const root = mount(false, { status: 'accepted', hourlyRate: 20000, hours: 8, minHours: 4, maxHours: 10, items: [wedding] }, '2026-12-23')
    const rail = root.querySelector('aside')!.textContent

    expect(rail).toContain('8 Stunden')
    expect(rail).toContain('1.600,00')
  })
})
