// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { router } from '@inertiajs/vue3'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Images from './Images.vue'
import { StorageUnavailableError, UploadError } from '@/admin/lib/multipartUpload'

const mocks = vi.hoisted(() => ({
  tray: {} as {
    rows: { name: string; status: string; error?: string }[]
    precheck: { cause?: string } | null
    cancel: () => void
    retry: () => void
    recheck: () => void
  },
  upload: vi.fn(),
  check: vi.fn(),
}))

vi.mock('@/admin/lib/multipartUpload', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/admin/lib/multipartUpload')>()),
  checkDuplicates: (...args: unknown[]) => mocks.check(...args),
  uploadFile: mocks.upload,
}))
vi.mock('@/admin/components/gallery/UploadTray.vue', () => ({
  default: {
    props: ['rows', 'precheck'],
    emits: ['cancel', 'retry', 'recheck', 'close'],
    setup(props: any, { emit }: any) {
      return () => {
        mocks.tray = {
          rows: props.rows,
          precheck: props.precheck,
          cancel: () => emit('cancel'),
          retry: () => emit('retry'),
          recheck: () => emit('recheck'),
        }
        return h('span', props.rows.map((row: any) => row.status).join())
      }
    },
  },
}))

// SSR string render through the real compiler and the real i18n catalog —
// vue-tsc cannot see whether Alle (activeSetId === null) actually reaches a
// combined view, or whether the density control actually leaves the
// template while it is active. This does.
function render(props: Record<string, unknown>) {
  const i18n = createI18n({ legacy: false, locale: 'de', messages: { de } })
  const app = createSSRApp(Images, props)
  app.use(i18n)
  return renderToString(app)
}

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
const assets = [photo('1', 'a'), photo('2', 'b', 2)]

const gallery = { id: 'g1' }
const base = { gallery, sets, assets, failedAssets: [], pendingUploads: [] }

// The shape every gallery actually starts in (Gallery::booted() creates
// exactly one set) — R22 fixed Record.vue handing this pane activeSetId:
// null here, which left no way to reach the sole set's own controls.
const soloSet = [sets[0]]
const soloAssets = [assets[0]]
const solo = { gallery, sets: soloSet, assets: soloAssets, failedAssets: [], pendingUploads: [] }

describe('Images', () => {
  // R22: a freshly created gallery has exactly one set, and the record column
  // hides Alle along with the rest of its row list while there is only
  // one — so this is the state every gallery starts in, not an edge case.
  it('a gallery with only one set: heads with its name, offers upload, sort and size', async () => {
    const html = await render({ ...solo, activeSetId: 'a' })

    expect(html).toContain('Highlights')
    expect(html).not.toContain('aria-current')
    expect(html).toContain(de.media.upload)
    expect(html).toContain('role="combobox"')
    expect(html).toContain(de.galleryRecord.sizeLabel)
  })

  // useLocalStorage and the grid both need a browser; the string render checks headers and controls.
  it('Alle: heads every set as a section and leaves sorting out (R21)', async () => {
    const html = await render({ ...base, activeSetId: null })

    expect(html).toContain('aria-label="Highlights"')
    expect(html).toContain('aria-label="Trauung"')
    expect(html).toContain(de.galleryRecord.addSet)
    expect(html).not.toContain('role="combobox"')
  })

  it('a single set: heads with its own name, count and the sort select', async () => {
    const html = await render({ ...base, activeSetId: 'a' })

    expect(html).toContain('aria-label="Highlights"')
    expect(html).not.toContain('aria-label="Trauung"')
    expect(html).toContain('>1<')
    expect(html).toContain('role="combobox"')
  })

  it('the favourites filter keeps only matching pictures and drops sets without one', async () => {
    const html = await render({ ...base, activeSetId: null, favoriteKeys: ['2.jpg'] })

    expect(html).toContain('aria-label="Trauung"')
    expect(html).not.toContain('aria-label="Highlights"')
    expect(html).toContain('Favoriten 1')
    expect(html).not.toContain(de.galleryRecord.addSet)
  })

  it('a favourites filter without a match stays on and says so', async () => {
    const root = document.createElement('div')
    root.innerHTML = await render({ ...base, activeSetId: null, favoriteKeys: [] })

    expect(root.textContent).toContain(de.galleryRecord.favoritesEmptyTitle)
    expect(root.textContent).toContain(de.galleryRecord.favoritesEmptyBody)
    expect(root.querySelector('section')).toBeNull()
    expect(root.querySelector<HTMLInputElement>('input[type="radio"]:checked')?.value).toBe('favorites')
  })

  it('tags only a set guests can see', async () => {
    const guests = await render({ ...base, activeSetId: 'a' })
    const internal = await render({ ...base, activeSetId: 'b' })

    expect(guests).toContain(de.galleryRecord.setAccess.guests)
    expect(internal).not.toContain(de.galleryRecord.setAccess.guests)
  })

  it('leaves the selection bar out while nothing is selected', async () => {
    const html = await render({ ...base, activeSetId: null })

    expect(html).not.toContain(de.galleryRecord.moveToSet)
  })

  // Alle hat kein Zielset, nimmt Bilder aber trotzdem an — das Ziel klaert
  // uploadTarget, notfalls ueber den Set-Dialog.
  it('offers the upload action while Alle is open', async () => {
    const html = await render({ ...base, activeSetId: null })

    expect(html).toContain(de.media.upload)
  })

  it('offers the upload action once a real set is open', async () => {
    const html = await render({ ...base, activeSetId: 'a' })

    expect(html).toContain(de.media.upload)
  })

  it('an empty gallery is the empty state naming the target set, without a toolbar', async () => {
    const html = await render({ ...solo, assets: [], activeSetId: 'a' })

    expect(html).toContain(de.galleryRecord.emptyTitle)
    expect(html).toContain('Highlights')
    expect(html).not.toContain(de.galleryRecord.filterAll)
  })

  it('surfaces a Failed asset with its retry action', async () => {
    const html = await render({
      ...base,
      activeSetId: 'a',
      failedAssets: [{ publicId: 'f1', filename: 'IMG_1.jpg', error: 'defekt' }],
    })

    expect(html).toContain('IMG_1.jpg')
    expect(html).toContain(de.media.retryProcessing)
  })

  // The gap between "bytes are up" and "asset exists" — G-03's own ingest
  // queue, not yet an Asset row. Placeholder tiles, not a hidden picture,
  // so a gallery holding uploads that have not reached the grid yet does
  // not read as empty.
  it('shows a pending upload as a placeholder tile, not a picture', async () => {
    const html = await render({
      ...base,
      activeSetId: 'a',
      pendingUploads: [{ id: 'u1', setId: 'a', filename: 'IMG_9.jpg', stage: 'processing' }],
    })

    expect(html).toContain('IMG_9.jpg')
    expect(html).toContain(de.media.processing)
  })

  it('labels a still-transferring upload differently from one waiting on ingest', async () => {
    const html = await render({
      ...base,
      activeSetId: 'a',
      pendingUploads: [{ id: 'u1', setId: 'a', filename: 'IMG_9.jpg', stage: 'transferring' }],
    })

    expect(html).toContain(de.media.transferring)
    expect(html).not.toContain(de.media.processing)
  })

  // The set header count stays the truth about pictures that exist — a
  // pending upload sits beside it as a second, honest number rather than
  // inflating the first one before anything was actually ingested.
  it('keeps the picture count and the pending count apart in the header', async () => {
    const html = await render({
      ...base,
      activeSetId: 'a',
      pendingUploads: [{ id: 'u1', setId: 'a', filename: 'IMG_9.jpg', stage: 'processing' }],
    })

    expect(html).toContain('>1<')
    expect(html).toContain(de.media.pendingCount.split(' | ')[0])
  })

  it('leaves the pending count out while nothing is pending', async () => {
    const html = await render({ ...base, activeSetId: 'a' })

    expect(html).not.toContain(de.media.processing)
    expect(html).not.toContain(de.media.transferring)
  })

  // A set with no pictures yet but an upload in flight is not the empty
  // state — the drop zone must not swallow the whole picture area while
  // there is a placeholder tile to show.
  it('a set with only a pending upload does not fall back to the empty state', async () => {
    const html = await render({
      ...solo,
      activeSetId: 'a',
      assets: [],
      pendingUploads: [{ id: 'u1', setId: 'a', filename: 'IMG_9.jpg', stage: 'processing' }],
    })

    expect(html).toContain('IMG_9.jpg')
    expect(html).not.toContain(de.galleryRecord.emptyTitle)
  })
})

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
    mocks.upload.mockReset()
    mocks.check.mockReset()
  })

  beforeEach(() => mocks.check.mockResolvedValue([]))

  // 3:2 at 200px high is 300px wide: three to a 1000px row.
  const many = Array.from({ length: 12 }, (_, i) => photo(`p${i}`, 'a'))

  it('cuts a set in Alle after two rows until all are asked for', async () => {
    const root = await mount({ ...base, assets: many, activeSetId: null })
    const tiles = () => root.querySelectorAll('[data-tile-open]').length
    const button = [...root.querySelectorAll('button')].find((el) => el.textContent?.trim() === 'Alle 12 anzeigen')

    expect(tiles()).toBeLessThan(12)

    await click(button)

    expect(tiles()).toBe(12)
    expect(root.textContent).not.toContain('Alle 12 anzeigen')
  })

  it('offers cover and download only while exactly one picture is selected; Escape clears', async () => {
    const root = await mount({ ...base, assets: many, activeSetId: 'a' })
    const bar = () => root.querySelector('[role="toolbar"]')
    const check = (id: string) => root.querySelector(`[data-check="${id}"]`)

    await click(check('p0'))

    expect(bar()?.textContent).toContain(de.galleryRecord.asCover)
    expect(bar()?.querySelector('a')?.getAttribute('href')).toBe('/galerien/g1/bilder/p0/original')

    await click(root.querySelectorAll('[data-tile-open]')[1])

    expect(bar()?.textContent).toContain('2 ausgewählt')
    expect(bar()?.textContent).not.toContain(de.galleryRecord.asCover)
    expect(bar()?.querySelector('a')).toBeNull()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await settle()

    expect(bar()).toBeNull()
    expect(document.activeElement).toBe(check('p1'))
  })

  it('asks before deleting the selection; cancel and Escape keep it', async () => {
    const destroy = vi.spyOn(router, 'delete').mockImplementation(() => {})
    const root = await mount({ ...base, assets: many, activeSetId: 'a' })
    const bar = () => root.querySelector('[role="toolbar"]')
    const dialog = () => document.querySelector('[role="alertdialog"]')
    const button = (scope: Element | null, label: string) =>
      [...(scope?.querySelectorAll('button') ?? [])].find((el) => el.textContent?.trim() === label)

    await click(root.querySelector('[data-check="p0"]'))
    await click(root.querySelectorAll('[data-tile-open]')[1])
    await click(button(bar(), de.common.delete))

    expect(dialog()?.textContent).toContain('2 Bilder löschen?')
    expect(destroy).not.toHaveBeenCalled()

    await click(button(dialog(), de.common.cancel))

    expect(dialog()).toBeNull()
    expect(bar()?.textContent).toContain('2 ausgewählt')
    expect(destroy).not.toHaveBeenCalled()

    await click(button(bar(), de.common.delete))
    expect(dialog()?.contains(document.activeElement)).toBe(true)
    document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
    await settle()

    expect(dialog()).toBeNull()
    expect(bar()?.textContent).toContain('2 ausgewählt')
    expect(destroy).not.toHaveBeenCalled()

    await click(button(bar(), de.common.delete))
    await click(button(dialog(), de.common.delete))

    expect(dialog()).toBeNull()
    expect(destroy).toHaveBeenCalledTimes(1)
    expect(destroy).toHaveBeenCalledWith('/galerien/g1/bilder', expect.objectContaining({ data: { asset_ids: ['p0', 'p1'] } }))
  })

  it('names a single picture in the singular', async () => {
    const root = await mount({ ...base, assets: many, activeSetId: 'a' })

    await click(root.querySelector('[data-check="p0"]'))
    await click([...root.querySelectorAll('[role="toolbar"] button')].find((el) => el.textContent?.trim() === de.common.delete))

    expect(document.querySelector('[role="alertdialog"]')?.textContent).toContain('Bild löschen?')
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

  it('aborts the running upload and drops the queue when it leaves', async () => {
    const root = await mount({ ...solo, activeSetId: 'a' })
    const input = root.querySelector<HTMLInputElement>('input[type="file"]')!
    const signals: AbortSignal[] = []
    mocks.upload.mockImplementation((...args: unknown[]) => new Promise((_, reject) => {
      const signal = args[5] as AbortSignal
      signals.push(signal)
      signal.addEventListener('abort', () => reject(new Error('aborted')))
    }))
    Object.defineProperty(input, 'files', { value: [new File(['x'], 'one.jpg'), new File(['x'], 'two.jpg')], configurable: true })
    input.dispatchEvent(new Event('change'))
    await settle()

    expect(signals.map((signal) => signal.aborted)).toEqual([false])

    app!.unmount()
    app = undefined
    await settle()

    expect(signals.map((signal) => signal.aborted)).toEqual([true])
  })

  it('starts nothing when it leaves during the duplicate check', async () => {
    const root = await mount({ ...solo, activeSetId: 'a' })
    const input = root.querySelector<HTMLInputElement>('input[type="file"]')!
    Object.defineProperty(input, 'files', { value: [new File(['x'], 'one.jpg')], configurable: true })
    input.dispatchEvent(new Event('change'))
    app!.unmount()
    app = undefined
    await settle()

    expect(mocks.upload).not.toHaveBeenCalled()
  })

  it('queues a second upload behind the running one; cancel drops both, retry runs the failed row', async () => {
    const root = await mount({ ...solo, activeSetId: 'a' })
    const input = root.querySelector<HTMLInputElement>('input[type="file"]')!
    const add = async (name: string) => {
      Object.defineProperty(input, 'files', { value: [new File(['x'], name)], configurable: true })
      input.dispatchEvent(new Event('change'))
      await settle()
    }
    mocks.upload.mockImplementation(
      (...args: unknown[]) => new Promise((_, reject) => (args[5] as AbortSignal).addEventListener('abort', () => reject(new Error('aborted')))),
    )

    await add('one.jpg')
    await add('two.jpg')

    expect(mocks.tray.rows.map((row) => row.status)).toEqual(['uploading', 'queued'])

    mocks.tray.cancel()
    await settle()

    expect(mocks.tray.rows).toEqual([])

    mocks.upload.mockRejectedValueOnce(new TypeError('offline')).mockResolvedValue({ gallerySetId: 'a' })
    await add('three.jpg')

    expect(mocks.tray.rows[0]).toMatchObject({ status: 'error', error: de.media.connectionLost })

    mocks.tray.retry()
    await settle()

    expect(mocks.tray.rows[0]).toMatchObject({ status: 'done' })
  })

  describe('upload failures', () => {
    const choose = async (root: HTMLElement, names: string[]) => {
      const input = root.querySelector<HTMLInputElement>('input[type="file"]')!
      Object.defineProperty(input, 'files', { value: names.map((name) => new File(['x'], name)), configurable: true })
      input.dispatchEvent(new Event('change'))
      await settle()
    }

    it('retries a failed precheck with the same files and set, once per double click', async () => {
      vi.spyOn(console, 'error').mockImplementation(() => {})
      const root = await mount({ ...base, activeSetId: 'b' })
      mocks.check.mockRejectedValueOnce(new Error('500 Internal Server Error'))
      mocks.upload.mockResolvedValue({ gallerySetId: 'b' })

      await choose(root, ['one.jpg', 'two.jpg'])

      expect(mocks.tray.precheck).toEqual({ files: expect.any(Array), setId: 'b', cause: undefined })
      expect(mocks.upload).not.toHaveBeenCalled()

      mocks.tray.recheck()
      mocks.tray.recheck()
      await settle()

      expect(mocks.check).toHaveBeenCalledTimes(2)
      expect(mocks.check.mock.calls[1]).toEqual(mocks.check.mock.calls[0])
      expect(mocks.tray.precheck).toBeNull()
      expect(mocks.upload.mock.calls.map((call) => [(call[1] as File).name, call[3]])).toEqual([['one.jpg', 'b'], ['two.jpg', 'b']])
    })

    it('keeps the status line of a failed transfer off the row', async () => {
      vi.spyOn(console, 'error').mockImplementation(() => {})
      const root = await mount({ ...solo, activeSetId: 'a' })
      mocks.upload.mockRejectedValue(new Error('500 Internal Server Error'))

      await choose(root, ['one.jpg'])

      expect(mocks.tray.rows[0]).toMatchObject({ status: 'error', error: undefined })
      expect(console.error).toHaveBeenCalled()
    })

    it('keeps a cause the server named readable, on the row and on the precheck', async () => {
      const root = await mount({ ...solo, activeSetId: 'a' })
      const cause = 'Speicher nicht erreichbar. Später erneut versuchen.'
      mocks.upload.mockRejectedValue(new StorageUnavailableError(cause))

      await choose(root, ['one.jpg'])
      expect(mocks.tray.rows[0]).toMatchObject({ status: 'error', error: cause })

      mocks.check.mockRejectedValueOnce(new UploadError('Datei zu groß.'))
      await choose(root, ['two.jpg'])
      expect(mocks.tray.precheck?.cause).toBe('Datei zu groß.')
    })
  })

  describe('stalled upload', () => {
    const file = new File(['x'], 'IMG_9.jpg', { lastModified: 1_749_000_000_123 })
    const upload = { id: 'u1', setId: 'a', filename: 'IMG_9.jpg', size: 1, modifiedAt: 1_749_000_000_000, stage: 'stalled' }
    const stalled = { ...solo, activeSetId: 'a', assets: [], pendingUploads: [upload] }
    const button = (root: HTMLElement, label: string) =>
      [...root.querySelectorAll('button')].find((el) => el.textContent?.trim() === label)
    const fetched = () => vi.spyOn(globalThis, 'fetch').mockImplementation(async () => new Response('{}'))
    const repick = async (root: HTMLElement, chosen: File) => {
      await click(button(root, de.media.reupload))
      const input = root.querySelector<HTMLInputElement>('input[type="file"]:not([multiple])')!
      Object.defineProperty(input, 'files', { value: [chosen], configurable: true })
      input.dispatchEvent(new Event('change'))
      await settle()
    }

    it('reads as not uploaded, with both ways out', async () => {
      const root = await mount(stalled)

      expect(root.textContent).toContain(de.media.failed)
      expect(button(root, de.media.reupload)).toBeDefined()
      expect(button(root, de.common.remove)).toBeDefined()
      expect(root.textContent).not.toContain(de.media.transferring)
      expect(root.textContent).not.toContain(de.media.pendingCount.split(' | ')[0])
      expect(root.textContent).not.toContain(de.galleryRecord.emptyTitle)
    })

    it('leaves an upload running in another tab alone', async () => {
      const fetch = fetched()
      const root = await mount({ ...stalled, pendingUploads: [{ ...upload, stage: 'transferring' }] })

      expect(root.textContent).toContain(de.media.transferring)
      expect(root.textContent).toContain(de.media.pendingCount.split(' | ')[0])
      expect(fetch).not.toHaveBeenCalled()
    })

    it('re-sends the same file into its row without a duplicate check', async () => {
      const actual = await vi.importActual<typeof import('@/admin/lib/multipartUpload')>('@/admin/lib/multipartUpload')
      mocks.upload.mockImplementation(actual.uploadFile)
      vi.spyOn(console, 'error').mockImplementation(() => {})
      const fetch = vi.spyOn(globalThis, 'fetch').mockImplementation(() => new Promise<Response>(() => {}))
      const root = await mount(stalled)

      await repick(root, file)

      expect(mocks.check).not.toHaveBeenCalled()
      expect(fetch.mock.calls.map(([url, init]) => [url, init?.method])).toEqual([['/galerien/g1/uploads', 'POST']])
      expect(JSON.parse(fetch.mock.calls[0][1]!.body as string)).toEqual({
        filename: 'IMG_9.jpg',
        file_size: 1,
        file_modified_at: 1_749_000_000_123,
        gallery_set_id: 'a',
      })
      expect(button(root, de.media.reupload)).toBeUndefined()
    })

    it('shows the row again when re-sending fails', async () => {
      mocks.upload.mockRejectedValue(new TypeError('offline'))
      const root = await mount(stalled)

      await repick(root, file)

      expect(button(root, de.media.reupload)).toBeDefined()
    })

    it('refuses another file and sends nothing', async () => {
      const fetch = fetched()
      const root = await mount(stalled)

      await repick(root, new File(['xy'], 'IMG_9.jpg', { lastModified: 1_749_000_000_000 }))

      expect(root.querySelector('[role="alert"]')?.textContent).toBe(de.media.otherFile)
      expect(mocks.upload).not.toHaveBeenCalled()
      expect(fetch).not.toHaveBeenCalled()
    })

    it('removes the row on request', async () => {
      const fetch = fetched()
      const reload = vi.spyOn(router, 'reload').mockImplementation(() => {})
      const root = await mount(stalled)

      await click(button(root, de.common.remove))

      expect(fetch).toHaveBeenCalledWith('/uploads/u1', expect.objectContaining({ method: 'DELETE' }))
      expect(reload).toHaveBeenCalledWith({ only: ['pendingUploads'] })
    })
  })
})
