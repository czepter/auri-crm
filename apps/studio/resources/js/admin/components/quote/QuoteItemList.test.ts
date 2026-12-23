// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import de from '../../../locales/de.json'
import QuoteItemList from './QuoteItemList.vue'

const item = (id: string, netTotal: number, selectable = false, selected = false) => ({
  id, title: id, description: null, netTotal, isIncluded: false, selectable, selected,
})

const quote = (overrides: Record<string, unknown>) => ({
  status: 'accepted', pricingMode: 'choice', hourlyRate: null, hours: null, minHours: null, timeTitle: null, timeSortOrder: 0,
  items: [], total: 0, ...overrides,
})

function render(props: Record<string, unknown>) {
  const root = document.createElement('div')
  const app = createApp({ render: () => h(QuoteItemList, { quote: props as never }) })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)

  const text = (selector: string) => [...root.querySelectorAll(selector)].map((row) => ({
    title: row.firstElementChild!.textContent!.replace(/\s+/g, ' ').trim(),
    amount: row.lastElementChild!.textContent!.trim(),
  }))
  const cents = (row: { amount: string }) => Number(row.amount.replace(/[^\d]/g, ''))

  return { root, booked: text('[data-booked]'), notChosen: text('[data-not-chosen]'), cents }
}

describe('QuoteItemList', () => {
  it('lists the booked lines first and the deselected ones under their own heading', () => {
    const { root, booked, notChosen, cents } = render(quote({
      total: 84000,
      items: [item('Reportage', 60000), item('Album', 35000, true, false), item('Video', 190000, true, false), item('Drucke', 24000, true, true)],
    }))

    expect(booked.map((row) => row.title.split(' ')[0])).toEqual(['Reportage', 'Drucke'])
    expect(booked.reduce((sum, row) => sum + cents(row), 0)).toBe(84000)
    expect(notChosen.map((row) => row.title.split(' ')[0])).toEqual(['Album', 'Video'])
    expect(root.textContent).toContain(de.quotes.notChosen)
  })

  it('shows no heading when nothing was deselected', () => {
    const { root, booked, notChosen } = render(quote({ items: [item('Reportage', 60000), item('Drucke', 24000, true, true)] }))

    expect(booked).toHaveLength(2)
    expect(notChosen).toHaveLength(0)
    expect(root.textContent).not.toContain(de.quotes.notChosen)
  })

  it('marks pickable and preselected lines before the acceptance', () => {
    const { root, booked } = render(quote({
      status: 'sent',
      items: [item('Reportage', 60000), item('Album', 35000, true, false), item('Drucke', 24000, true, true)],
    }))

    expect(booked).toHaveLength(3)
    expect(booked[0].title).not.toContain(de.quotes.pickable)
    expect(booked[1].title).toContain(de.quotes.pickable)
    expect(booked[2].title).toContain(de.quotes.preselected)
    expect(root.textContent).not.toContain(de.quotes.notChosen)
  })

  it('keeps a classic quote as it was', () => {
    const { booked, notChosen } = render(quote({ pricingMode: 'classic', items: [item('Reportage', 60000), item('Album', 35000, true, false)] }))

    expect(booked).toHaveLength(2)
    expect(booked.map((row) => row.title).join()).not.toContain(de.quotes.pickable)
    expect(notChosen).toHaveLength(0)
  })

  it('counts the hours into the booked lines of a quote with an hourly rate', () => {
    const { booked, notChosen, cents } = render(quote({
      hourlyRate: 15000, hours: 4, timeSortOrder: 0, total: 84000,
      items: [item('Album', 35000, true, false), item('Drucke', 24000, true, true)],
    }))

    expect(booked[0].title).toBe('4 Stunden')
    expect(booked.reduce((sum, row) => sum + cents(row), 0)).toBe(84000)
    expect(notChosen).toHaveLength(1)
  })
})
