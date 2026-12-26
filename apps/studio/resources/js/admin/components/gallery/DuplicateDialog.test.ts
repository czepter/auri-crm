// @vitest-environment happy-dom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import DuplicateDialog from './DuplicateDialog.vue'

describe('DuplicateDialog', () => {
  let app: ReturnType<typeof createApp> | undefined

  async function text(published: boolean[]) {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(DuplicateDialog, {
      open: true,
      duplicates: published.map((value, i) => ({ filename: `${i}.jpg`, size: 10, published: value })),
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve))

    return document.body.textContent
  }

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
  })

  it('says nothing about customers for unpublished duplicates', async () => {
    expect(await text([false, false])).not.toContain('Kunden sehen')
  })

  it('warns about one published duplicate', async () => {
    expect(await text([true, false])).toContain(
      'Kunden sehen das alte Bild, bis Du die Galerie neu veröffentlichst. Muss es sofort weg, zieh die Galerie zurück.',
    )
  })

  it('warns about several published duplicates', async () => {
    expect(await text([true, true])).toContain(
      'Kunden sehen die alten Bilder, bis Du die Galerie neu veröffentlichst. Müssen sie sofort weg, zieh die Galerie zurück.',
    )
  })
})
