// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import SendByMailView from './SendByMailView.vue'

vi.mock('@inertiajs/vue3', async () => await import('../../../../../.storybook/inertia'))
vi.mock('./DocumentEditor.vue', () => ({ default: { name: 'DocumentEditor', template: '<div />' } }))

describe('mail preview', () => {
  it('splits paragraphs where the server does', async () => {
    const root = document.createElement('div')
    createApp({
      render: () => h(SendByMailView, {
        recipients: [],
        subject: 'Angebot',
        message: { blocks: [{ type: 'paragraph', data: { text: 'Eins<br><br><br>Zwei' } }] },
        mailHtml: '<p>%%NACHRICHT%%</p>',
      }),
    })
      .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
      .mount(root)
    await nextTick()

    expect(root.querySelector('iframe')!.getAttribute('srcdoc')).toBe('<p>Eins</p><p>Zwei</p>')
  })
})
