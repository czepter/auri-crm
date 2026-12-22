// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest'
import { createApp, createSSRApp, nextTick } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GalleryNav from './GalleryNav.vue'
import GallerySetMenu from './GallerySetMenu.vue'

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

    expect(html).toContain(de.galleryRecord.addSet)
    expect(html).toMatch(/Trauung<\/span><!--[^>]*--><span class="ml-auto[^"]*tabular-nums[^"]*">12</)
    expect(html.match(new RegExp(`aria-label="${de.galleryRecord.setGuestsOn}"`, 'g'))).toHaveLength(1)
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

  it.each(['bilder', 'gestaltung', 'einstellungen', 'aktivitaet'])('shows the sets in %s', async (area) => {
    const html = await render({ nav: nav([set('a', 'Highlights', 4), set('b', 'Trauung', 3)]), area, activeSetId: null, galleryId: 'g' })

    expect(html).toContain('Highlights')
    expect(html).toContain(de.galleryRecord.addSet)
    expect(html).toMatch(/Bilder <span[^>]*>7</)
  })

  it.each([['guests', 'true'], ['internal', 'false']])('checks the guest entry of a %s set: %s', async (access, checked) => {
    document.body.innerHTML = ''
    const app = createApp(GallerySetMenu, { galleryId: 'g', set: { id: 'a', name: 'Highlights', access }, index: 0, total: 1 })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(document.body.appendChild(document.createElement('div')))
    document.querySelector('button')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await nextTick()
    await nextTick()

    expect(document.querySelector('[role="menuitemcheckbox"]')?.getAttribute('aria-checked')).toBe(checked)
    app.unmount()
  })
})
