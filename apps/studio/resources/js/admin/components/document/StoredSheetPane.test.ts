// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import StoredSheetPane from './StoredSheetPane.vue'

describe('StoredSheetPane', () => {
  it('loads, offers a retry after a failure and then shows the sheet', async () => {
    const fetch = vi.fn()
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce(new Response('', { status: 500 }))
      .mockResolvedValueOnce(new Response('<head></head><body></body>'))
    vi.stubGlobal('fetch', fetch)

    const host = document.body.appendChild(document.createElement('div'))
    const app = createApp(StoredSheetPane, { url: '/rechnungen/1/vorschau' })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(host)

    const retry = () => [...host.querySelectorAll('button')].find((button) => button.textContent?.includes(de.help.retry))
    const settle = async () => {
      await new Promise((resolve) => setTimeout(resolve))
      await nextTick()
    }

    expect(host.querySelector('[aria-busy="true"]')).not.toBeNull()

    for (let attempt = 0; attempt < 2; attempt++) {
      await settle()
      expect(host.querySelector('[role="alert"]')).not.toBeNull()
      expect(host.textContent).not.toContain(de.quotes.zoomFit)
      retry()!.click()
    }

    await settle()

    expect(host.querySelector('[role="alert"]')).toBeNull()
    expect(host.querySelector('iframe')).not.toBeNull()
    expect(fetch).toHaveBeenCalledTimes(3)
    app.unmount()
    vi.unstubAllGlobals()
  })
})
