// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'

const mocks = vi.hoisted(() => ({
  checkDuplicates: vi.fn(),
  uploadFile: vi.fn(),
  abortUpload: vi.fn(),
}))

vi.mock('@/admin/lib/multipartUpload', () => ({
  checkDuplicates: mocks.checkDuplicates,
  uploadFile: mocks.uploadFile,
  abortUpload: mocks.abortUpload,
  UploadError: class UploadError extends Error {},
  StorageUnavailableError: class StorageUnavailableError extends Error {},
  xsrfHeader: () => ({}),
}))

import Images from './Images.vue'

describe('Images batch upload progress and per-file retry (819-D4)', () => {
  let app: ReturnType<typeof createApp> | undefined

  const settle = () => new Promise((resolve) => setTimeout(resolve, 60))

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
    vi.clearAllMocks()
  })

  it('keeps files 1, 2, 4, 5 done when file 3 fails, shows error on file 3, and single-retries only file 3', async () => {
    const UploadErrorCtor = (await import('@/admin/lib/multipartUpload')).UploadError
    mocks.checkDuplicates.mockResolvedValue([])

    let file3Attempts = 0
    mocks.uploadFile.mockImplementation(async (_url: string, file: File, onProgress: (p: { partsDone: number; partsTotal: number; bytesDone: number }) => void, setId: string) => {
      onProgress({ partsDone: 1, partsTotal: 2, bytesDone: Math.floor(file.size / 2) })
      if (file.name === 'bild-3.jpg') {
        file3Attempts += 1
        if (file3Attempts === 1) {
          throw new UploadErrorCtor('Serverfehler (500)')
        }
      }
      onProgress({ partsDone: 2, partsTotal: 2, bytesDone: file.size })
      return { gallerySetId: setId }
    })

    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(Images, {
      gallery: { id: 'g1' },
      sets: [{ id: 's1', name: 'Highlights', count: 0, sortKey: 'taken_at', density: 'medium', access: 'guests' }],
      assets: [],
      activeSetId: 's1',
      failedAssets: [],
      pendingUploads: [],
    })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    await settle()

    const files = [1, 2, 3, 4, 5].map((n) => new File(['x'.repeat(100)], `bild-${n}.jpg`, { type: 'image/jpeg' }))
    const input = root.querySelector<HTMLInputElement>('input[type="file"][multiple]')!
    Object.defineProperty(input, 'files', { value: files, configurable: true })
    input.dispatchEvent(new Event('change'))
    await settle()

    expect(mocks.uploadFile).toHaveBeenCalledTimes(5)

    // Per-file rows exist for all 5 files, with error strictly on bild-3.jpg
    const rows = [...root.querySelectorAll<HTMLElement>('[data-upload-row]')]
    expect(rows.length).toBe(5)

    const byName = Object.fromEntries(rows.map((el) => [el.dataset.uploadRow!, el]))
    expect(byName['bild-1.jpg']?.dataset.uploadStatus).toBe('done')
    expect(byName['bild-2.jpg']?.dataset.uploadStatus).toBe('done')
    expect(byName['bild-3.jpg']?.dataset.uploadStatus).toBe('error')
    expect(byName['bild-3.jpg']?.textContent).toContain('Serverfehler (500)')
    expect(byName['bild-4.jpg']?.dataset.uploadStatus).toBe('done')
    expect(byName['bild-5.jpg']?.dataset.uploadStatus).toBe('done')

    // Single-file retry button sits on file 3 and only re-uploads file 3
    const retryBtn = byName['bild-3.jpg']!.querySelector<HTMLButtonElement>('[data-upload-retry]')
    expect(retryBtn).not.toBeNull()
    retryBtn!.click()
    await settle()

    expect(mocks.uploadFile).toHaveBeenCalledTimes(6)
    expect(mocks.uploadFile.mock.calls[5][1].name).toBe('bild-3.jpg')
    expect(root.querySelector<HTMLElement>('[data-upload-row="bild-3.jpg"]')?.dataset.uploadStatus).toBe('done')
  })
})
