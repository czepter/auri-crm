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
        }),
    })
      .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
      .mount(root)
    await nextTick()

    const field = document.body.querySelector<HTMLInputElement>('input[aria-label="Kommentar"]')!
    field.value = 'Schön'
    field.dispatchEvent(new Event('input'))
    await nextTick()

    const send = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Senden')!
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
        }),
    })
      .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
      .mount(root)
    await nextTick()

    const link = [...document.body.querySelectorAll('a')].find((a) => a.textContent?.trim() === 'Herunterladen')!

    expect(link.getAttribute('href')).toBe('/galerien/g1/download/bild?key=a')
  })
})
