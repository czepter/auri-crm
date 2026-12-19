import { describe, expect, it } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GalleryNav from './GalleryNav.vue'

function render(props: Record<string, unknown>) {
  const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
  const app = createSSRApp(GalleryNav, props)
  app.use(i18n)
  return renderToString(app)
}

const set = (key: string, label: string, count: number, tag: string | null = null) => ({
  key, label, translate: false, href: `/galerien/g/bilder/${key}`, count, reorderable: true, tag,
})

const nav = (children: ReturnType<typeof set>[]) => ({
  cover: null,
  tabs: [
    { key: 'bilder', label: 'galleryRecord.tab.bilder', href: '/galerien/g/bilder', count: null, countTo: null, children },
    { key: 'gestaltung', label: 'galleryRecord.tab.gestaltung', href: '/galerien/g/gestaltung', count: null, countTo: null, children: [] },
  ],
})

describe('GalleryNav', () => {
  it('names every set with its count and hides its actions behind one labelled button', async () => {
    const html = await render({
      nav: nav([set('a', 'Highlights', 0, 'galleryRecord.guestsTag'), set('b', 'Trauung', 12)]),
      area: 'bilder',
      activeSetId: 'a',
      galleryId: 'g',
    })

    expect(html).toContain(de.galleryRecord.sets)
    expect(html).toContain(de.galleryRecord.addSet)
    expect(html).toMatch(/Highlights<\/span><span[^>]*>\(0\)/)
    expect(html).toMatch(/Trauung<\/span><span[^>]*>\(12\)/)
    expect(html).toContain('aria-label="Aktionen für Set Highlights"')
    expect(html).toContain('aria-label="Aktionen für Set Trauung"')
    expect(html).toContain('title="Highlights"')
    expect(html).not.toContain(de.common.rename)
    expect(html).not.toContain(de.common.remove)
  })

  it('offers the grip to the mouse only', async () => {
    const html = await render({ nav: nav([set('a', 'Highlights', 0), set('b', 'Trauung', 3)]), area: 'bilder', activeSetId: null, galleryId: 'g' })

    expect(html.match(/draggable="true"/g)).toHaveLength(2)
    expect(html.match(/draggable="true" aria-hidden="true"/g)).toHaveLength(2)
  })

  it('leaves the sets folded away in another area', async () => {
    const html = await render({ nav: nav([set('a', 'Highlights', 0)]), area: 'gestaltung', activeSetId: null, galleryId: 'g' })

    expect(html).not.toContain('Highlights')
    expect(html).not.toContain(de.galleryRecord.addSet)
  })
})
