import { describe, expect, it } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GalleryGates from './GalleryGates.vue'

function render(props: Record<string, unknown>) {
  const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
  const app = createSSRApp(GalleryGates, props)
  app.use(i18n)
  return renderToString(app)
}

describe('GalleryGates', () => {
  it('masks a set value, offers a copy and no control to change it', async () => {
    const html = await render({ gates: { viewPassword: 'testwert', downloadPin: 'testcode' }, messaging: true })

    expect(html).toContain('••••••••')
    expect(html).not.toContain('testwert')
    expect(html).toContain(de.gallery.copy)
    expect(html).not.toContain(de.gallery.gateOff)
    expect(html).not.toContain('<form')
    expect(html).not.toContain('<input')
    expect(html.match(/<button/g)).toHaveLength(2)
  })

  it('says Nicht gesetzt for an unset gate', async () => {
    const html = await render({ gates: { viewPassword: null, downloadPin: null }, messaging: true })

    expect(html.split(de.gallery.gateOff)).toHaveLength(3)
    expect(html).not.toContain('<button')
    expect(html).toContain('Das Studio ändert das Passwort.')
    expect(html).toContain('Das Studio setzt den Code.')
  })

  it('links Schreibt uns to the mailbox when messaging is on, else to the contact section', async () => {
    const on = await render({ gates: { viewPassword: null, downloadPin: null }, messaging: true })
    const off = await render({ gates: { viewPassword: null, downloadPin: null }, messaging: false })

    expect(on).toContain(`href="/nachrichten">${de.portal.galleryGateWrite}</a>`)
    expect(off).toContain(`href="/#kontakt">${de.portal.galleryGateWrite}</a>`)
    expect(off).not.toContain('/nachrichten')
  })
})
