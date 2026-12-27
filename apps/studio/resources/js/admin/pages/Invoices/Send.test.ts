// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Send from './Send.vue'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    router: { ...inertia.router, post: (url: string, data: unknown, options: unknown) => post(url, data, options) },
    usePage: () => ({ url: '/rechnungen/inv-1/versenden', props: { errors: {} } }),
  }
})

vi.mock('@/admin/components/templates/DocumentEditor.vue', () => ({
  default: { name: 'DocumentEditor', template: '<div />' },
}))

afterEach(() => {
  document.body.innerHTML = ''
  post.mockClear()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

async function mount(sentOn: string | null, message = 'Hallo Lena') {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({
    render: () => h(Send, {
      invoiceId: 'inv-1',
      invoice: { number: 'RE-2026-0001', date: '20.08.2026', amount: 119_000, statusLabel: 'Offen', sentOn },
      sendToken: 'tok-1',
      recipients: [{ name: 'Lena Meier', email: 'lena@example.test' }],
      subject: 'Rechnung RE-2026-0001',
      message,
      mailHtml: '<p>%%NACHRICHT%%</p>',
    }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await settle()
  return root
}

const button = (label: string, within: ParentNode = document) =>
  [...within.querySelectorAll('button')].find((el) => el.textContent?.trim() === label)!

it('prevents double-click from posting twice on first send', async () => {
  const root = await mount(null)
  const submit = button('Senden', root)

  submit.click()
  submit.click()
  await settle()

  expect(post).toHaveBeenCalledTimes(1)
  expect(post.mock.calls[0][1]).toMatchObject({ resend: false, send_token: 'tok-1' })
})

it('shows already-sent date and requires confirmation before resending', async () => {
  const root = await mount('20.08.2026')

  expect(root.textContent).toContain('Schon versendet am 20.08.2026.')

  button('Senden', root).click()
  await settle()

  expect(post).not.toHaveBeenCalled()
  const dialog = document.querySelector<HTMLElement>('[role="alertdialog"]')!
  expect(dialog.textContent).toContain('Rechnung RE-2026-0001 wurde schon am 20.08.2026 versendet. Erneut senden?')

  button('Erneut senden', dialog).click()
  await settle()

  expect(post).toHaveBeenCalledTimes(1)
  expect(post.mock.calls[0][1]).toMatchObject({ resend: true, send_token: 'tok-1' })
})

it('shows names with & cleanly in mail preview while keeping HTML escaped', async () => {
  const root = await mount(null, 'Hallo Anna & Ben <script>,\n\nanbei die Rechnung.')
  const srcdoc = root.querySelector('iframe')?.getAttribute('srcdoc') ?? ''

  expect(srcdoc).toContain('Hallo Anna &amp; Ben &lt;script&gt;,')
  expect(srcdoc).not.toContain('&amp;amp;')
  expect(srcdoc).not.toContain('<script>')
})
