// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it } from 'vitest'
import de from '../../../locales/de.json'
import MailEditor, { type MailText } from './MailEditor.vue'

const apps: { unmount: () => void }[] = []
afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
})

async function mount(locked = false) {
  const events: { done: MailText[]; close: number } = { done: [], close: 0 }
  const host = document.createElement('div')
  document.body.append(host)
  const app = createApp({
    render: () =>
      h(MailEditor, {
        workflowId: 'w1',
        title: 'Mail',
        path: 'Anfrage › Mail',
        badge: null,
        locked,
        channel: 'mail',
        text: { subject: 'Termin', body: 'Hallo ' },
        cases: [],
        onDone: (text: MailText) => events.done.push(text),
        onClose: () => events.close++,
      }),
  }).use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(host)
  apps.push(app)
  await nextTick()
  const body = host.querySelector<HTMLTextAreaElement>('[data-mail-body] textarea')!
  const type = async (value: string) => {
    body.value = value
    body.dispatchEvent(new Event('input'))
    await nextTick()
  }
  const key = async (init: KeyboardEventInit) => {
    body.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, ...init }))
    await nextTick()
  }
  return { host, body, type, key, events }
}

it('goes straight back without changes', async () => {
  const { key, events } = await mount()
  await key({ key: 'Escape' })
  expect(events.close).toBe(1)
})

it('asks before leaving with changes and applies them on request', async () => {
  const { type, key, events } = await mount()
  await type('Hallo Lea')
  await key({ key: 'Escape' })
  expect(events.close).toBe(0)
  const apply = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Übernehmen')
  expect(apply).toBeDefined()
  apply!.click()
  await nextTick()
  expect(events.done).toEqual([{ subject: 'Termin', body: 'Hallo Lea' }])
})

it('applies with Ctrl+Enter', async () => {
  const { type, key, events } = await mount()
  await type('Hallo Lea')
  await key({ key: 'Enter', ctrlKey: true })
  expect(events.done).toEqual([{ subject: 'Termin', body: 'Hallo Lea' }])
})

it('inserts a placeholder at the caret', async () => {
  const { host, body, events, key } = await mount()
  body.focus()
  body.setSelectionRange(6, 6)
  const vorname = [...host.querySelectorAll('li button')].find((b) => b.textContent?.trim() === 'Vorname') as HTMLButtonElement
  vorname.click()
  await nextTick()
  await key({ key: 'Enter', ctrlKey: true })
  expect(events.done).toEqual([{ subject: 'Termin', body: 'Hallo {Vorname}' }])
})

it('shows a locked mail without input', async () => {
  const { host, key, events } = await mount(true)
  expect(host.querySelector('fieldset')!.disabled).toBe(true)
  expect(host.querySelector<HTMLTextAreaElement>('[data-mail-body] textarea')!.value).toBe('Hallo ')
  await key({ key: 'Enter', ctrlKey: true })
  expect(events).toEqual({ done: [], close: 1 })
})
