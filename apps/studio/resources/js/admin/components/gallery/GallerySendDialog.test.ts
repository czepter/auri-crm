// @vitest-environment happy-dom
import { type App, createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import GallerySendDialog from './GallerySendDialog.vue'

vi.mock('@inertiajs/vue3', () => ({
  router: { post: vi.fn(), patch: vi.fn() },
}))

const apps: App[] = []

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
})

function mountDialog(options: { publishable: boolean; albumReminderAfterDays: number | null; albumLimit?: number | null }) {
  const root = document.createElement('div')
  document.body.appendChild(root)
  const open = ref(false)
  const tab = ref<'mail' | 'link'>('mail')

  const app = createApp({
    render: () =>
      h(GallerySendDialog, {
        open: open.value,
        'onUpdate:open': (v: boolean) => { open.value = v },
        tab: tab.value,
        'onUpdate:tab': (v: 'mail' | 'link') => { tab.value = v },
        gallery: {
          id: 'g-1',
          title: 'Lena & Jonas',
          slug: 'lena-jonas',
          url: 'https://example.test/g-1',
          signinUrl: 'https://example.test/signin',
          guestImages: 10,
          hasCover: true,
          expiresAt: '2027-03-31',
          downloadRule: 'open',
          albumLimit: options.albumLimit ?? 40,
          albumDeadlineOn: null,
          albumReminderAfterDays: options.albumReminderAfterDays,
          viewPassword: null,
          downloadPin: null,
          mailMessage: null,
          mailBlocker: null,
        },
        sets: [],
        total: 10,
        recipient: { name: 'Lena & Jonas', email: 'lena@example.test' },
        publishable: options.publishable,
        notice: null,
      }),
  })

  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)

  return {
    async openDialog() {
      open.value = true
      await nextTick()
      await nextTick()
    },
  }
}

describe('GallerySendDialog reminder default (M3.3)', () => {
  it('defaults 7-day album reminder to unchecked when re-sending an already published gallery without reminder setting', async () => {
    vi.mocked(router.post).mockClear()
    const dialog = mountDialog({ publishable: false, albumReminderAfterDays: null })
    await dialog.openDialog()

    const checkbox = document.body.querySelector<HTMLButtonElement>('#send-album-reminder')
    expect(checkbox).not.toBeNull()
    expect(checkbox?.getAttribute('data-state')).toBe('unchecked')

    const sendBtn = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Senden')
    sendBtn?.click()
    await nextTick()

    expect(router.post).toHaveBeenCalledWith(
      '/galerien/g-1/veroeffentlichen',
      expect.objectContaining({ album_reminder_after_days: null }),
      expect.any(Object),
    )
  })

  it('defaults 7-day album reminder to checked on initial publish of a gallery with album limit', async () => {
    const dialog = mountDialog({ publishable: true, albumReminderAfterDays: null })
    await dialog.openDialog()

    const checkbox = document.body.querySelector<HTMLButtonElement>('#send-album-reminder')
    expect(checkbox?.getAttribute('data-state')).toBe('checked')
  })
})
