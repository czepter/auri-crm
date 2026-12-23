// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import de from '../../../locales/de.json'
import QuoteTermsCard from './QuoteTermsCard.vue'

describe('QuoteTermsCard', () => {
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
})
