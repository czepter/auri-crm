// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GalleryEmailSheet from './GalleryEmailSheet.vue'
import GallerySlideshow from './GallerySlideshow.vue'
import Show from '@/portal/pages/Gallery/Show.vue'

vi.mock('@inertiajs/vue3', () => ({
  router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), reload: vi.fn() },
  useForm: (initial: Record<string, unknown>) => ({
    ...initial,
    errors: {},
    processing: false,
    post: vi.fn(),
    reset: vi.fn(),
  }),
  usePage: () => ({
    props: {
      portalBranding: { displayName: 'Atelier Nordlicht' },
      portalNav: { messaging: false },
    },
  }),
}))

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('GallerySlideshow vs GalleryEmailSheet (Nachtrag b)', () => {
  it('does not swallow "f" or Tab when typing in an input inside GalleryEmailSheet', async () => {
    const onFavorite = vi.fn()
    const container = document.createElement('div')
    document.body.appendChild(container)

    const Host = defineComponent({
      setup() {
        const index = ref(0)
        return () => [
          h(GallerySlideshow, {
            index: index.value,
            'onUpdate:index': (v: number) => { index.value = v },
            title: 'Hochzeit',
            label: 'Alle',
            assets: [
              { key: 'g/a.jpg', width: 200, height: 100, src: '/galerie-bilder/v1/g/a.jpg' },
              { key: 'g/b.jpg', width: 200, height: 100, src: '/galerie-bilder/v1/g/b.jpg' },
            ],
            favorites: true,
            hearted: () => false,
            onFavorite,
          }),
          h(GalleryEmailSheet, { galleryId: 'gal-1' }),
        ]
      },
    })

    const app = createApp(Host).use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(container)
    await nextTick()

    const input = container.querySelector<HTMLInputElement>('[data-testid="email-confirm-input"]')!
    expect(input).not.toBeNull()
    input.focus()

    const fEvent = new KeyboardEvent('keydown', { key: 'f', bubbles: true, cancelable: true })
    input.dispatchEvent(fEvent)
    expect(fEvent.defaultPrevented).toBe(false)
    expect(onFavorite).not.toHaveBeenCalled()

    const tabEvent = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true })
    input.dispatchEvent(tabEvent)
    expect(tabEvent.defaultPrevented).toBe(false)

    app.unmount()
  })

  it('exits fullscreen and closes slideshow when guest favorite opens GalleryEmailSheet in Show.vue', async () => {
    let fsEl: Element | null = null
    const exitFullscreen = vi.fn(async () => {
      fsEl = null
      document.dispatchEvent(new Event('fullscreenchange'))
    })
    Object.defineProperty(document, 'fullscreenElement', {
      configurable: true,
      get: () => fsEl,
    })
    Object.defineProperty(document, 'exitFullscreen', {
      configurable: true,
      value: exitFullscreen,
    })
    HTMLElement.prototype.requestFullscreen = vi.fn(async function (this: HTMLElement) {
      fsEl = this
      document.dispatchEvent(new Event('fullscreenchange'))
    })

    const container = document.createElement('div')
    document.body.appendChild(container)

    const app = createApp(Show, {
      gallery: { id: 'gal-1', title: 'Hochzeit', date: null, venue: null, expiresAt: null, url: 'https://example.test/g' },
      project: null,
      unlocked: true,
      preview: false,
      design: { theme: 'dark', cover: 'zentriert', flow: 'zeilen', typography: 'klassisch', spacing: 'mittel' },
      coverImage: { key: 'g/a.jpg', focal: null },
      offers: { downloads: false, original: false, lists: true, comments: true, hide: false, share: false },
      intro: false,
      locked: false,
      needsEmailVerification: true,
      downloadAfterPayment: false,
      payUrl: null,
      unbilled: null,
      openInvoice: null,
      setName: null,
      signinUrl: null,
      shareUrl: 'https://example.test/g',
      assets: [{ key: 'g/a.jpg', width: 200, height: 100, src: '/galerie-bilder/v1/g/a.jpg' }],
      hiddenAssets: [],
      lists: null,
      album: null,
      favorited: [],
      gates: null,
      guests: null,
    }).use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

    app.mount(container)
    await nextTick()

    const slideshowBtn = [...container.querySelectorAll('button')].find((b) => b.textContent?.includes('Diashow'))!
    expect(slideshowBtn).toBeDefined()
    slideshowBtn.click()
    await nextTick()

    expect(container.querySelector('[aria-label="Diashow"]')).not.toBeNull()
    expect(fsEl).not.toBeNull()

    // Guest presses "f" in slideshow -> opens email confirmation sheet
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'f', bubbles: true, cancelable: true }))
    await nextTick()
    await nextTick()

    const emailSheet = container.querySelector('[data-testid="email-confirm-sheet"]')
    expect(emailSheet).not.toBeNull()
    // Slideshow must no longer cover the email sheet or hold fullscreen
    expect(container.querySelector('[aria-label="Diashow"]')).toBeNull()
    expect(exitFullscreen).toHaveBeenCalled()
    expect(fsEl).toBeNull()

    // Typing "f" in the email input works freely
    const input = container.querySelector<HTMLInputElement>('[data-testid="email-confirm-input"]')!
    input.focus()
    const keyF = new KeyboardEvent('keydown', { key: 'f', bubbles: true, cancelable: true })
    input.dispatchEvent(keyF)
    expect(keyF.defaultPrevented).toBe(false)

    app.unmount()
  })
})
