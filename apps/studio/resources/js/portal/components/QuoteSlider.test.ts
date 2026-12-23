// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '../../locales/de.json'
import QuoteSlider from './QuoteSlider.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const stub = await import('../../../../.storybook/inertia')

  return { ...stub, useForm: (data: Record<string, unknown>) => Object.assign(stub.useForm(data), { post }) }
})

function mount(
  hasImage = false,
  overrides: Record<string, unknown> = {},
  acceptedAt: string | null = null,
  canAccept = false,
  page: Record<string, unknown> = {}
) {
  setPage(page)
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
    render: () => h(QuoteSlider, { project: { id: 'p1', name: 'P' }, quote, canAccept, expired: false, acceptedAt }),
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

// AURIC-317: verborgener Rabatt schon in den Preisen, der Betrag ist der gespeicherte.
describe('QuoteSlider with folded prices', () => {
  it('shows the stored amount and no discount row, whatever the rounded lines add up to', () => {
    const root = mount(false, {
      status: 'accepted',
      hourlyRate: 11481,
      hours: 6,
      minHours: 4,
      maxHours: 10,
      discountHidden: true,
      timeAmount: 68886,
      net: 115379,
      vatMode: 'standard',
      vatRate: 1900,
      vatLines: [{ rate: 1900, net: 115379, vat: 21922 }],
      items: [{ ...wedding, netTotal: 46495 }],
    }, '2026-12-23')
    const rail = root.querySelector('aside')!.textContent!

    expect(rail).toContain('688,86')
    expect(rail).toMatch(/Netto\s*1\.153,79/)
    expect(rail).toContain('1.373,01')
    expect(rail).not.toContain('Rabatt')
    expect(covered(root)!.textContent).toContain('464,95')
  })
})

// AURIC-311: der Kunde liest, was er zahlt; die Raten teilen genau diesen Betrag.
describe('QuoteSlider with VAT', () => {
  const standard = { vatMode: 'standard', vatRate: 1900, vatNote: null }
  const stages = [
    { label: 'Anzahlung', percent: 30, minimum: 0 },
    { label: 'Rest', percent: 70, minimum: 0 },
  ]
  const album = { id: 'album', title: 'Album', netTotal: 25000, vatRate: null, selectable: true, selected: true, isIncluded: false, hasImage: false }
  const rail = (root: Element) => root.querySelector('aside')!.textContent!

  it('shows the gross total, the tax line and stages of the gross after a toggle', async () => {
    const root = mount(false, { ...standard, paymentStages: stages, items: [wedding, { ...album, selected: false }] })

    expect(rail(root)).toContain('702,10')
    expect(rail(root)).toMatch(/USt\. 19 %\s*112,10/)

    root.querySelector('label')!.click()
    await nextTick()

    expect(rail(root)).toContain('999,60')
    expect(rail(root)).toContain('inkl. 19 % USt.')
    expect(rail(root)).toMatch(/Netto\s*840,00/)
    expect(rail(root)).toMatch(/USt\. 19 %\s*159,60/)
    expect(rail(root)).toMatch(/Anzahlung\s*300,00/)
    expect(rail(root)).toMatch(/Rest\s*699,60/)
  })

  it('taxes the hours at the quote rate', async () => {
    const root = mount(false, { ...standard, status: 'sent', hourlyRate: 25000, hours: 7, minHours: 4, maxHours: 10, items: [] })

    expect(rail(root)).toContain('2.082,50')

    const range = root.querySelector<HTMLInputElement>('input[type="range"]')!
    range.value = '8'
    range.dispatchEvent(new Event('input'))
    await nextTick()

    expect(rail(root)).toContain('2.380,00')
  })

  it.each([
    [false, ['Rabatt']],
    [true, []],
  ])('taxes each line at its own rate after the discount (hidden: %s)', (discountHidden, visible) => {
    const print = { ...album, id: 'print', title: 'Abzug', netTotal: 10000, vatRate: 700, selectable: false }
    const root = mount(false, { ...standard, discountType: 'percentage', discountValue: 1000, discountHidden, items: [wedding, print] })

    expect(rail(root)).toContain('728,19')
    expect(rail(root)).toContain('inkl. USt.')
    expect(rail(root)).toMatch(/USt\. 19 %\s*100,89/)
    expect(rail(root)).toMatch(/USt\. 7 %\s*6,30/)
    for (const text of ['Rabatt']) {
      if (visible.includes(text)) expect(rail(root)).toContain(text)
      else expect(root.textContent).not.toContain(text)
    }
  })

  it('prints the § 19 note without a tax line', () => {
    const note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.'
    const root = mount(false, { vatMode: 'small_business', vatRate: 0, vatNote: note, paymentStages: stages.map((stage) => ({ ...stage, percent: 50 })), items: [wedding, album] })

    expect(rail(root)).toContain(note)
    expect(rail(root)).toContain('840,00')
    expect(rail(root)).not.toContain('USt.')
    expect(rail(root)).toMatch(/Anzahlung\s*420,00/)
  })
})

describe('QuoteSlider accept', () => {
  const open = (page: Record<string, unknown> = { portalQuoteLegal: { agb: '/agb' } }) => mount(false, {}, null, true, page)
  const signature = (root: Element) => root.querySelector<HTMLInputElement>('aside input[autocomplete="name"]')!
  const terms = (root: Element) => root.querySelector<HTMLElement>('#slider-terms')!
  const button = (root: Element, area: string) => [...root.querySelectorAll<HTMLButtonElement>(`${area} button`)].find((node) => node.textContent!.includes('nnehmen'))!
  const described = (root: Element, control: Element) => root.querySelector(`[id="${control.getAttribute('aria-describedby')}"]`)?.textContent

  it.each(['aside', '[data-testid="accept-bar"]'])('sends nothing and walks to the first open field from %s', async (area) => {
    post.mockClear()
    const root = open()

    expect(button(root, area).disabled).toBe(false)
    button(root, area).click()
    await nextTick()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(signature(root))
    expect(signature(root).getAttribute('aria-invalid')).toBe('true')
    expect(described(root, signature(root))).toBe('Bitte gib deinen Vor- und Nachnamen ein.')
    expect(terms(root).getAttribute('aria-invalid')).toBe('true')
    expect(described(root, terms(root))).toBe('Bitte bestätige die Bedingungen.')

    signature(root).value = 'Anna Meier'
    signature(root).dispatchEvent(new Event('input'))
    await nextTick()

    expect(signature(root).hasAttribute('aria-invalid')).toBe(false)
    expect(root.textContent).not.toContain('Bitte gib deinen')

    button(root, area).click()
    await nextTick()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(terms(root))

    terms(root).click()
    await nextTick()

    expect(root.textContent).not.toContain('Bitte bestätige')

    button(root, area).click()

    expect(post).toHaveBeenCalledOnce()
    root.remove()
  })

  it('keeps the bar above the tabbar only where there is one', () => {
    const bar = (root: Element) => root.querySelector('[data-testid="accept-bar"]')!.className

    expect(bar(open({}))).toContain('bottom-0')
    expect(bar(open({}))).not.toContain('56px')
    expect(bar(open({ portalNav: { messaging: false } }))).toContain('bottom-[calc(56px+env(safe-area-inset-bottom))]')
  })

  it('fades only the blocks that were not booked', () => {
    const block = (id: string, selected: boolean) => ({ id, title: id, netTotal: 100, selectable: true, selected, isIncluded: false, hasImage: false })
    const root = mount(false, { status: 'accepted', items: [block('Booked', true), block('Skipped', false)] }, '2026-12-23')
    const [booked, skipped] = [...root.querySelectorAll('label')]

    expect(booked.closest('.opacity-45')).toBeNull()
    expect(skipped.classList.contains('opacity-45')).toBe(true)
  })
})
