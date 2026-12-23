// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../.storybook/inertia'
import de from '../../locales/de.json'
import QuoteSlider from './QuoteSlider.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../.storybook/inertia'))

function mount(hasImage = false) {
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
  } as unknown as App.Quotes.Data.QuoteData
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({
    render: () => h(QuoteSlider, { project: { id: 'p1', name: 'P' }, quote, canAccept: false, expired: false, acceptedAt: null }),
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
