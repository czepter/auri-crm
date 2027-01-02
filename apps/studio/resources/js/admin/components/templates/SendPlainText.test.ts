// @vitest-environment happy-dom
import { createApp, h, nextTick, type Component } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import QuoteSend from '@/admin/pages/Quotes/Send.vue'
import SendDraft from '@/admin/pages/Automation/SendDraft.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return { ...inertia, router: { ...inertia.router, post } }
})

vi.mock('./DocumentEditor.vue', () => ({ default: { name: 'DocumentEditor', template: '<div />' } }))

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
})

const text = 'Kopie an <kunde@example.org> & Co.\n\nViele Grüße'
const recipient = { name: 'Lena Meier', email: 'lena@example.test' }

describe('plain text handed to the message editor', () => {
  it.each<[string, Component, Record<string, unknown>]>([
    ['quote', QuoteSend, { projectId: 'p-1', quote: { id: 'q-1' }, recipientName: recipient.name, recipientEmail: recipient.email, subject: 'Angebot', message: text }],
    ['inbox draft', SendDraft, { draftId: 'd-1', recipients: [recipient], subject: 'Entwurf', body: text }],
  ])('sends the %s message as written', async (_, page, props) => {
    const root = document.createElement('div')
    document.body.append(root)
    createApp({ render: () => h(page, { ...props, mailHtml: '<p>%%NACHRICHT%%</p>' }) })
      .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
      .mount(root)
    await nextTick()

    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Senden')!.click()
    await new Promise((resolve) => setTimeout(resolve))

    expect(post.mock.calls[0][1].message).toBe(text)
  })
})
