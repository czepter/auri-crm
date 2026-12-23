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
  it('shows one image per page of an uploaded original and reloads them all after an image error', async () => {
    const fetch = vi.fn().mockImplementation(async () => Response.json({ pages: 2 }))
    vi.stubGlobal('fetch', fetch)

    const host = document.body.appendChild(document.createElement('div'))
    const app = createApp(StoredSheetPane, { url: '/rechnungen/1/datei' })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(host)

    const sources = () => [...host.querySelectorAll('img')].map((image) => image.getAttribute('src'))
    const settle = async () => {
      await new Promise((resolve) => setTimeout(resolve))
      await nextTick()
    }
    await settle()

    expect(sources()).toEqual(['/rechnungen/1/datei/1', '/rechnungen/1/datei/2'])
    expect(host.textContent).toContain(de.quotes.zoomFit)

    host.querySelectorAll('img')[1].dispatchEvent(new Event('error'))
    await nextTick()

    expect(host.querySelector('[role="alert"]')).not.toBeNull()
    expect(sources()).toEqual([])

    ;[...host.querySelectorAll('button')].find((button) => button.textContent?.includes(de.help.retry))!.click()
    await settle()

    expect(host.querySelector('[role="alert"]')).toBeNull()
    expect(sources()).toHaveLength(2)
    expect(fetch).toHaveBeenCalledTimes(2)
    app.unmount()
    vi.unstubAllGlobals()
  })
})
