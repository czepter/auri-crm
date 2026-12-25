// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import { router, setPage, usePage } from '../../../../../.storybook/inertia'
import de from '../../../locales/de.json'
import Send from './Send.vue'

vi.mock('@inertiajs/vue3', () => import('../../../../../.storybook/inertia'))
vi.mock('@/admin/components/templates/DocumentEditor.vue', () => ({ default: { render: () => null } }))

describe('Quotes/Send follow-up', () => {
  it('shows the blocker and does not post', async () => {
    const post = vi.fn()
    router.post = post as never
    setPage({ auth: { user: {}, can: [] } })
    const reason = 'Lena hat keinen Portal-Zugang mehr. Angebot herunterladen und selbst schicken.'

    const root = document.body.appendChild(document.createElement('div'))
    const app = createApp({
      render: () => h(Send, {
        projectId: 'p1', quote: { id: 'q1' } as never, recipientName: 'Lena', recipientEmail: 'lena@example.test',
        blocker: reason, subject: 'Ihr Angebot', message: 'Hallo Lena,', mailHtml: '', followUp: true,
      }),
    })
    app.config.globalProperties.$page = usePage() as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await nextTick()

    const button = [...root.querySelectorAll('button')].find((entry) => entry.textContent?.trim() === de.sendMail.submit)!

    expect(root.querySelector('#send-reason')?.textContent).toBe(reason)
    expect(button.getAttribute('aria-disabled')).toBe('true')
    expect(button.getAttribute('aria-describedby')).toBe('send-reason')

    button.click()
    await nextTick()

    expect(post).not.toHaveBeenCalled()
    app.unmount()
  })
})
