// @vitest-environment happy-dom
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import GalleryLightbox from './GalleryLightbox.vue'

const assets = [{ key: 'a', width: 300, height: 200, src: '/galerie-bilder/v1/a' }]

describe('GalleryLightbox comments', () => {
  it('sends with a button, confirms, and empties the named field', async () => {
    const posted: string[] = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        if (init?.method === 'POST') {
          posted.push(JSON.parse(init.body as string).body)

          return new Response(JSON.stringify({ comment: { key: 'a', body: 'Schön', author: 'Anna', own: true, createdAt: '2026-12-01T10:00:00Z' } }))
        }

        return new Response(JSON.stringify({ favorited: [], comments: [] }))
      }),
    )

    const root = document.createElement('div')
    document.body.appendChild(root)
    createApp({
      render: () =>
        h(GalleryLightbox, {
          modelValue: 0,
          galleryId: 'g1',
          title: 'Hochzeit',
          assets,
          lists: null,
          offers: { downloads: false, original: false, lists: false, comments: true, hide: false, share: false },
          shareUrl: 'https://x.test/g',
          unhiding: false,
          hearted: () => false,
        }),
    })
      .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
      .mount(root)
    await nextTick()

    const field = document.body.querySelector<HTMLInputElement>('input[aria-label="Kommentar"]')!
    field.value = 'Schön'
    field.dispatchEvent(new Event('input'))
    await nextTick()

    const send = [...document.body.querySelectorAll('button')].find((b) => b.getAttribute('aria-label') === 'Senden')!
    send.click()
    await vi.waitFor(() => expect(posted).toEqual(['Schön']))
    await vi.waitFor(() => expect(field.value).toBe(''))

    expect(document.body.querySelector('[role="status"]')!.textContent).toBe('Gesendet')
  })
})

describe('GalleryLightbox download', () => {
  it('links the picture on screen, not the whole gallery', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ favorited: [], comments: [] }))))

    const root = document.createElement('div')
    document.body.appendChild(root)
    createApp({
      render: () =>
        h(GalleryLightbox, {
          modelValue: 0,
          galleryId: 'g1',
          title: 'Hochzeit',
          assets,
          lists: null,
          offers: { downloads: true, original: true, lists: false, comments: false, hide: false, share: false },
          shareUrl: 'https://x.test/g',
          unhiding: false,
          hearted: () => false,
        }),
    })
      .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
      .mount(root)
    await nextTick()

    const link = [...document.body.querySelectorAll('a')].find((a) => a.textContent?.trim() === 'Herunterladen')!

    expect(link.getAttribute('href')).toBe('/galerien/g1/download/bild?key=a')
  })
})

function mountBox(props: Record<string, unknown> = {}) {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ favorited: [], comments: [] }))))
  const root = document.createElement('div')
  document.body.appendChild(root)
  const events: Record<string, unknown[]> = {}
  createApp({
    render: () =>
      h(GalleryLightbox, {
        modelValue: 0,
        galleryId: 'g1',
        title: 'Hochzeit',
        assets,
        lists: null,
        offers: { downloads: false, original: false, lists: true, comments: false, hide: false, share: false },
        shareUrl: 'https://x.test/g',
        unhiding: false,
        hearted: () => false,
        onFavorite: (key: string) => (events.favorite = [...(events.favorite ?? []), key]),
        onPrivate: (key: string) => (events.private = [...(events.private ?? []), key]),
        ...props,
      }),
  })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)

  return events
}

const privateButton = () => [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Privat')

describe('GalleryLightbox single view', () => {
  it('offers Privat only to the client and hands the toggle up', async () => {
    mountBox()
    await nextTick()
    expect(privateButton()).toBeUndefined()

    document.body.innerHTML = ''
    const events = mountBox({ privateKeys: new Set(['a']) })
    await nextTick()
    expect(privateButton()?.getAttribute('aria-pressed')).toBe('true')

    privateButton()?.click()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'p' }))
    expect(events.private).toEqual(['a', 'a'])
  })

  it('leaves the keys to a dialog on top', async () => {
    document.body.innerHTML = ''
    const events = mountBox({ privateKeys: new Set(), paused: true })
    await nextTick()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'p' }))
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'f' }))
    expect(events.private).toBeUndefined()
    expect(events.favorite).toBeUndefined()
  })

  it('shows the album counter only when a list has a limit', async () => {
    document.body.innerHTML = ''
    mountBox({ lists: [{ id: 'herz', name: null, keys: [] }] })
    await nextTick()
    expect(document.body.textContent).not.toContain('Album')

    document.body.innerHTML = ''
    mountBox({ lists: [{ id: 'l1', name: 'Album', keys: ['a'], limit: 60 }] })
    await nextTick()
    expect(document.body.textContent).toContain('Album 1 von 60')
    expect(document.body.textContent).toContain('Im Album')
  })

  it('emits favorite on F', async () => {
    document.body.innerHTML = ''
    const events = mountBox()
    await nextTick()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'f' }))

    expect(events.favorite).toEqual(['a'])
  })

  it('announces the position politely', async () => {
    document.body.innerHTML = ''
    mountBox()
    await nextTick()
    const live = document.body.querySelector('[aria-live="polite"]')!

    expect(live.getAttribute('aria-atomic')).toBe('true')
    expect(live.textContent).toBe('Bild 1 von 1')
  })
})
