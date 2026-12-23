// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import PaperSheet from './PaperSheet.vue'

describe('PaperSheet', () => {
  it('shows one frame per page, each scrolled to its own, and never allows scripts', async () => {
    const host = document.body.appendChild(document.createElement('div'))
    const app = createApp(PaperSheet, { html: '<head></head><body class="doc-layout-classic"></body>', fit: false })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(host)

    const frames = () => [...host.querySelectorAll('iframe')]
    const docs = new Map<HTMLIFrameElement, { documentElement: { scrollWidth: number; scrollLeft: number } }>()
    let scrollWidth = 3 * 794
    async function load() {
      for (const frame of frames()) {
        if (!docs.has(frame)) {
          const doc = { documentElement: { scrollWidth, scrollLeft: 0 } }
          docs.set(frame, doc)
          Object.defineProperty(frame, 'contentDocument', { configurable: true, get: () => doc })
        }
        docs.get(frame)!.documentElement.scrollWidth = scrollWidth
        frame.dispatchEvent(new Event('load'))
      }
      await nextTick()
    }

    await load()
    await load()

    expect(frames().map((frame) => docs.get(frame)!.documentElement.scrollLeft)).toEqual([0, 794, 1588])
    expect(frames().map((frame) => frame.getAttribute('sandbox'))).toEqual(Array(3).fill('allow-same-origin'))

    scrollWidth = 794
    await load()

    expect(frames()).toHaveLength(1)
    app.unmount()
  })
})
