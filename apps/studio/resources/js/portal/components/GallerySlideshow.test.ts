// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GallerySlideshow from './GallerySlideshow.vue'

const assets = ['a', 'b', 'c'].map((key) => ({ key, width: 300, height: 200, src: `/galerie-bilder/v1/${key}` }))

function mountShow() {
  const root = document.createElement('div')
  document.body.appendChild(root)
  const index = ref(0)
  const ended: number[] = []
  const app = createApp({
    render: () =>
      h(GallerySlideshow, {
        index: index.value,
        'onUpdate:index': (value: number) => (index.value = value),
        title: 'Hochzeit',
        assets,
        label: 'Alle Bilder',
        favorites: true,
        hearted: () => false,
        onEnd: (at: number) => ended.push(at),
      }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)

  return { app, ended }
}

const live = () => document.body.querySelector('[aria-live="polite"]')!.textContent
const tick = async (ms: number) => {
  vi.advanceTimersByTime(ms)
  await nextTick()
}

describe('GallerySlideshow', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
  })

  it('reports progress and advances after five seconds', async () => {
    mountShow()
    await nextTick()
    const bar = document.body.querySelector('[role="progressbar"]')!

    expect(bar.getAttribute('aria-valuenow')).toBe('0')
    await tick(2500)
    expect(bar.getAttribute('aria-valuenow')).toBe('50')
    expect(live()).toBe('Hochzeit · Bild 1 von 3')

    await tick(2500)
    expect(live()).toBe('Hochzeit · Bild 2 von 3')
    expect(bar.getAttribute('aria-valuenow')).toBe('0')
  })

  it('stops advancing on Space', async () => {
    mountShow()
    await nextTick()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: ' ' }))
    await tick(10000)

    expect(live()).toBe('Hochzeit · Bild 1 von 3')
    expect(document.body.querySelector('button[aria-label="Abspielen"]')).not.toBeNull()
  })

  it('ends with the picture on screen', async () => {
    const { ended } = mountShow()
    await nextTick()
    await tick(5000)
    const end = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Beenden')!
    end.click()

    expect(ended).toEqual([1])
  })

  it('hides the controls after three seconds without input', async () => {
    mountShow()
    await nextTick()
    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]')!
    const overlay = () => dialog.querySelector('.bg-\\[linear-gradient\\(rgba\\(0\\,0\\,0\\,\\.7\\)\\,transparent\\)\\]')!

    expect(overlay().className).toContain('opacity-100')
    await tick(3000)
    expect(overlay().className).toContain('opacity-0')

    dialog.dispatchEvent(new Event('pointermove', { bubbles: true }))
    await nextTick()
    expect(overlay().className).toContain('opacity-100')
  })
})
