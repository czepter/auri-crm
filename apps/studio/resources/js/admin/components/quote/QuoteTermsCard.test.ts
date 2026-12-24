// @vitest-environment happy-dom
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import de from '../../../locales/de.json'
import QuoteTermsCard from './QuoteTermsCard.vue'

describe('QuoteTermsCard', () => {
  it('names only the second added stage', async () => {
    const stages = ref([{ percent: 100, label: 'Anzahlung', minimum: '', note: '', dueOn: '', fixed: false }])
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(QuoteTermsCard, { stages: stages.value, 'onUpdate:stages': (value) => (stages.value = value) }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    const add = [...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === de.quotes.addStage)!
    add.click()
    await nextTick()
    add.click()

    expect(stages.value.map((stage) => stage.label)).toEqual(['Anzahlung', de.quotes.stageNameBalance, ''])

    app.unmount()
  })

  it('shows a stage error under its own row', () => {
    const stage = { percent: 50, label: '', minimum: '', note: '', dueOn: '', fixed: false }
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(QuoteTermsCard, { stages: [{ ...stage, label: 'Anzahlung' }, stage], errors: { 'stages.1.label': 'Fehlt' } }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    const message = root.querySelector('p')!
    const inputs = root.querySelectorAll(`input[aria-label="${de.quotes.stageLabel}"]`)

    expect(message.textContent).toBe('Fehlt')
    expect(inputs[1].parentElement!.contains(message)).toBe(true)
    expect(inputs[1].getAttribute('aria-describedby')).toBe(message.id)
    expect(inputs[0].getAttribute('aria-describedby')).toBeNull()

    app.unmount()
  })

  it('hints at the due date on later stages without one', async () => {
    const stages = ref([
      { percent: 50, label: 'Bei der Zusage', minimum: '', note: '', dueOn: '', fixed: false },
      { percent: 50, label: 'Restzahlung', minimum: '', note: '', dueOn: '', fixed: false },
    ])
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(QuoteTermsCard, { stages: stages.value, 'onUpdate:stages': (value) => (stages.value = value) }),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    const hints = () => [...root.querySelectorAll('p')].filter((p) => p.textContent === de.quotes.stageDueOnAcceptance)
    const dates = () => root.querySelectorAll<HTMLInputElement>(`input[aria-label="${de.quotes.stageDue}"]`)

    expect(hints()).toHaveLength(1)
    expect(dates()[1].getAttribute('aria-describedby')).toBe(hints()[0].id)
    expect(dates()[0].getAttribute('aria-describedby')).toBeNull()

    dates()[1].value = '01.06.2027'
    dates()[1].dispatchEvent(new Event('input'))
    await nextTick()
    expect(hints()).toHaveLength(0)
    expect(dates()[1].getAttribute('aria-describedby')).toBeNull()

    dates()[1].value = ''
    dates()[1].dispatchEvent(new Event('input'))
    await nextTick()
    expect(hints()).toHaveLength(1)

    app.unmount()
  })
})
