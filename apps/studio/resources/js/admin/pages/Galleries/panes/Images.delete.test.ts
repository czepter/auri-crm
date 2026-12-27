// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Images from './Images.vue'

const sets = [
  { id: 'a', name: 'Highlights', count: 1, sortKey: 'taken_at', density: 'medium', access: 'guests' },
  { id: 'b', name: 'Trauung', count: 1, sortKey: 'filename', density: 'large', access: 'internal' },
]

const photo = (id: string, setId: string, favorites = 0) => ({
  id,
  key: `${id}.jpg`,
  setId,
  filename: `${id}.jpg`,
  src: `/bild/${id}`,
  width: 3000,
  height: 2000,
  favorites,
  isCover: false,
  published: false,
})
const gallery = { id: 'g1' }
const base = { gallery, sets, failedAssets: [], pendingUploads: [] }

describe('Images in the browser', () => {
  let app: ReturnType<typeof createApp> | undefined

  const settle = () => new Promise((resolve) => setTimeout(resolve, 50))

  async function mount(props: Record<string, unknown>) {
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ width: 1000, top: 0 } as DOMRect)
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(Images, props)
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    return root
  }

  const click = async (element: Element | null | undefined) => {
    ;(element as HTMLElement).click()
    await settle()
  }

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it.each([
    [1, 0, null],
    [0, 1, 'Kunden sehen dieses Bild, bis du die Galerie neu veröffentlichst. Muss es sofort weg, zieh die Galerie zurück.'],
    [1, 2, 'Kunden sehen diese Bilder, bis du die Galerie neu veröffentlichst. Müssen sie sofort weg, zieh die Galerie zurück.'],
    [0, 2, 'Kunden sehen diese Bilder, bis du die Galerie neu veröffentlichst. Müssen sie sofort weg, zieh die Galerie zurück.'],
  ])('warns before deleting %i unpublished and %i published pictures', async (drafts, live, hint) => {
    const assets = Array.from({ length: drafts + live }, (_, i) => ({ ...photo(`p${i}`, 'a'), published: i >= drafts }))
    const root = await mount({ ...base, assets, activeSetId: 'a' })

    for (const asset of assets) await click(root.querySelector(`[data-check="${asset.id}"]`))
    await click([...root.querySelectorAll('[role="toolbar"] button')].find((el) => el.textContent?.trim() === de.common.delete))

    const text = document.querySelector('[role="alertdialog"]')?.textContent
    if (hint === null) expect(text).not.toContain('Kunden sehen')
    else expect(text).toContain(hint)
  })
})
