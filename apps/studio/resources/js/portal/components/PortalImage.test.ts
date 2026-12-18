// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import de from '@/locales/de.json'
import PortalImage from './PortalImage.vue'

function mountImage() {
  const root = document.createElement('div')
  createApp({ render: () => h(PortalImage, { src: '/galerie-bilder/v/k?w=800&fmt=jpeg', alt: 'Hochzeit' }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)

  return root
}

describe('PortalImage', () => {
  it('shows the placeholder with a retry once the image fails, and requests again on retry', async () => {
    const root = mountImage()
    const first = root.querySelector('img')!
    expect(first.getAttribute('alt')).toBe('Hochzeit')

    first.dispatchEvent(new Event('error'))
    await nextTick()

    expect(root.querySelector('img')).toBeNull()
    expect(root.textContent).toContain('Bild lädt nicht.')

    root.querySelector('button')!.click()
    await nextTick()

    const second = root.querySelector('img')!
    expect(second).not.toBeNull()
    expect(second).not.toBe(first)
  })
})
