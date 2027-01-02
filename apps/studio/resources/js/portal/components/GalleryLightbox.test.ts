// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GalleryLightbox from './GalleryLightbox.vue'

import { router } from '@inertiajs/vue3'

vi.mock('@inertiajs/vue3', () => ({
  router: { post: vi.fn(), reload: vi.fn() },
}))

function mountLightbox(options: {
  lists?: { id: string; name: string | null; keys: string[]; limit?: number | null; locked?: boolean }[] | null
  comments?: { key: string; body: string; author: string; own: boolean; studio?: boolean; createdAt: string }[]
  needsEmailVerification?: boolean
  onRequestEmail?: () => void
  postResponse?: () => Response
} = {}) {
  const calls: { url: string; init?: RequestInit }[] = []
  vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = String(input)
    calls.push({ url, init })
    if (url.endsWith('/beteiligung')) {
      return new Response(JSON.stringify({ favorited: [], comments: options.comments ?? [] }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      })
    }
    if (url.endsWith('/kommentar')) {
      return options.postResponse
        ? options.postResponse()
        : new Response(JSON.stringify({
            comment: { key: 'g/a.jpg', body: 'Tolles Bild', author: 'Onkel Bernd', own: true, studio: false, createdAt: '2026-12-28T10:00:00Z' },
          }), { status: 201, headers: { 'Content-Type': 'application/json' } })
    }
    return new Response('{}', { status: 200 })
  }))

  const container = document.createElement('div')
  document.body.appendChild(container)
  const open = ref<number | null>(null)

  const Host = defineComponent({
    setup() {
      return () => h(GalleryLightbox, {
        modelValue: open.value,
        'onUpdate:modelValue': (v: number | null) => { open.value = v },
        galleryId: 'gal-1',
        title: 'Hochzeit',
        assets: [{ key: 'g/a.jpg', width: 200, height: 100, src: '/galerie-bilder/v1/g/a.jpg' }],
        lists: options.lists === undefined ? null : options.lists,
        offers: { downloads: false, original: false, lists: true, comments: true, hide: false, share: false },
        shareUrl: 'https://example.test/g',
        unhiding: false,
        hearted: () => false,
        needsEmailVerification: options.needsEmailVerification ?? false,
        onRequestEmail: options.onRequestEmail,
      })
    },
  })

  const app = createApp(Host).use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(container)

  return {
    container,
    calls,
    async openFirst() {
      open.value = 0
      await nextTick()
      await new Promise((r) => setTimeout(r, 10))
      await nextTick()
    },
    unmount() {
      app.unmount()
      container.remove()
    },
  }
}

afterEach(() => {
  vi.unstubAllGlobals()
  localStorage.clear()
})

describe('GalleryLightbox guest engagement & studio replies', () => {
  it('shows a name input for guests and sends name with comment payload', async () => {
    const mounted = mountLightbox({ lists: null })
    await mounted.openFirst()

    const nameInput = mounted.container.querySelector<HTMLInputElement>('[data-testid="comment-name"]')
    expect(nameInput).not.toBeNull()

    nameInput!.value = 'Onkel Bernd'
    nameInput!.dispatchEvent(new Event('input'))

    const commentInput = mounted.container.querySelector<HTMLInputElement>('input[placeholder="Kommentar schreiben …"]')!
    commentInput.value = 'Tolles Bild'
    commentInput.dispatchEvent(new Event('input'))
    await nextTick()

    const form = commentInput.closest('form')!
    form.dispatchEvent(new Event('submit', { cancelable: true }))
    await new Promise((r) => setTimeout(r, 10))
    await nextTick()

    const postCall = mounted.calls.find((c) => c.url.endsWith('/kommentar'))
    expect(postCall).toBeDefined()
    expect(JSON.parse(String(postCall!.init?.body))).toMatchObject({
      key: 'g/a.jpg',
      body: 'Tolles Bild',
      name: 'Onkel Bernd',
    })

    mounted.unmount()
  })

  it('shows a visible error alert when posting a comment fails', async () => {
    const mounted = mountLightbox({
      lists: null,
      postResponse: () => new Response(JSON.stringify({ message: 'E-Mail-Bestätigung erforderlich' }), { status: 403 }),
    })
    await mounted.openFirst()

    const nameInput = mounted.container.querySelector<HTMLInputElement>('[data-testid="comment-name"]')
    if (nameInput) {
      nameInput.value = 'Gast'
      nameInput.dispatchEvent(new Event('input'))
    }
    const commentInput = mounted.container.querySelector<HTMLInputElement>('input[placeholder="Kommentar schreiben …"]')!
    commentInput.value = 'Test'
    commentInput.dispatchEvent(new Event('input'))
    await nextTick()

    commentInput.closest('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await new Promise((r) => setTimeout(r, 10))
    await nextTick()

    const alert = mounted.container.querySelector('[role="alert"]')
    expect(alert).not.toBeNull()
    expect(alert!.textContent?.trim()).not.toBe('')

    mounted.unmount()
  })

  it('visually distinguishes studio replies from guest comments with identical display name', async () => {
    const mounted = mountLightbox({
      lists: null,
      comments: [
        { key: 'g/a.jpg', body: 'Gast als Studio', author: 'Atelier Nordlicht', own: false, studio: false, createdAt: '2026-12-28T10:00:00Z' },
        { key: 'g/a.jpg', body: 'Echte Antwort', author: 'Atelier Nordlicht', own: false, studio: true, createdAt: '2026-12-28T10:01:00Z' },
      ],
    })
    await mounted.openFirst()

    const badges = mounted.container.querySelectorAll('[data-studio-badge]')
    expect(badges).toHaveLength(1)
    expect(badges[0].closest('div')?.parentElement?.textContent).toContain('Echte Antwort')

    mounted.unmount()
  })

  it('offers an email confirmation action in the lightbox when guest email verification is required', async () => {
    const requested = vi.fn()
    const mounted = mountLightbox({
      lists: null,
      needsEmailVerification: true,
      onRequestEmail: requested,
    })
    await mounted.openFirst()

    const btn = mounted.container.querySelector<HTMLButtonElement>('[data-testid="request-email"]')
    expect(btn).not.toBeNull()
    btn!.click()
    await nextTick()
    expect(requested).toHaveBeenCalledTimes(1)

    mounted.unmount()
  })

  it('requests guest email on f key when gate is active and blocks album toggle on l key when album is locked', async () => {
    vi.mocked(router.post).mockClear()
    const requested = vi.fn()
    const guestMounted = mountLightbox({
      lists: null,
      needsEmailVerification: true,
      onRequestEmail: requested,
    })
    await guestMounted.openFirst()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'f', bubbles: true }))
    await nextTick()
    expect(requested).toHaveBeenCalledTimes(1)
    guestMounted.unmount()

    const clientMounted = mountLightbox({
      lists: [
        { id: 'herz', name: null, keys: [] },
        { id: 'album', name: 'Album', keys: ['g/a.jpg'], limit: 20, locked: true },
      ],
    })
    await clientMounted.openFirst()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'l', bubbles: true }))
    await nextTick()
    expect(router.post).not.toHaveBeenCalled()

    const albumBtn = Array.from(clientMounted.container.querySelectorAll('button'))
      .find((b) => b.textContent?.includes('Im Album'))
    expect(albumBtn?.disabled).toBe(true)
    clientMounted.unmount()
  })

  it('disables locked album checkbox in list menu mode when album has no limit', async () => {
    vi.mocked(router.post).mockClear()
    const mounted = mountLightbox({
      lists: [
        { id: 'herz', name: null, keys: [] },
        { id: 'album', name: 'Album', keys: ['g/a.jpg'], limit: null, locked: true },
      ],
    })
    await mounted.openFirst()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'l', bubbles: true }))
    await nextTick()

    const checkbox = mounted.container.querySelector<HTMLButtonElement>('[role="checkbox"]')
    expect(checkbox).not.toBeNull()
    expect(checkbox?.hasAttribute('disabled') || checkbox?.getAttribute('data-disabled') !== null).toBe(true)

    checkbox?.click()
    await nextTick()
    expect(router.post).not.toHaveBeenCalled()
    mounted.unmount()
  })
})
