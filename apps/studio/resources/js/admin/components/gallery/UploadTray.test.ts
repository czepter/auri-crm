// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import UploadTray, { type TrayRow } from './UploadTray.vue'

afterEach(() => {
  document.body.innerHTML = ''
})

const row = (name: string, status: TrayRow['status'], extra: Partial<TrayRow> = {}): TrayRow => ({
  key: name, file: new File([], name), name, size: 100, loaded: 0, percent: 0, status, ...extra,
})

function mount(rows: TrayRow[], precheck: { cause?: string } | null = null) {
  const on = { onCancel: vi.fn(), onRetry: vi.fn(), onRecheck: vi.fn(), onClose: vi.fn() }
  const root = document.body.appendChild(document.createElement('div'))
  createApp({ render: () => h(UploadTray, { rows, precheck, ...on }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)

  const press = (label: string) =>
    [...root.querySelectorAll('button')].find((button) => (button.getAttribute('aria-label') ?? button.textContent?.trim()) === label)!.click()

  return { root, press, ...on }
}

describe('UploadTray', () => {
  it('counts files in words and bytes on the bar while uploading', () => {
    const tray = mount([row('a.jpg', 'done'), row('b.jpg', 'uploading', { loaded: 50 }), row('c.jpg', 'queued'), row('d.jpg', 'queued')])

    expect(tray.root.textContent).toContain('1 von 4 Bildern hochgeladen')
    expect(tray.root.querySelector('[role=progressbar]')?.getAttribute('aria-valuenow')).toBe('38')
    expect(tray.root.querySelector('[role=status]')).not.toBeNull()
    tray.press(de.common.cancel)
    expect(tray.onCancel).toHaveBeenCalled()
  })

  it('alerts with each failed file and offers the retry', () => {
    const tray = mount([row('a.jpg', 'done'), row('DSC_1.jpg', 'error', { error: 'Datei zu groß.' })])

    expect(tray.root.querySelector('[role=alert]')?.textContent).toContain('Datei zu groß.')
    tray.press('DSC_1 erneut hochladen')
    tray.press(de.common.close)
    expect(tray.onRetry).toHaveBeenCalled()
    expect(tray.onClose).toHaveBeenCalled()
  })

  it('counts several failures and falls back to the generic reason', () => {
    const tray = mount([row('a.jpg', 'error'), row('b.jpg', 'error')])

    expect(tray.root.textContent).toContain('2 erneut hochladen')
    expect(tray.root.textContent).toContain('Nicht hochgeladen')
  })

  it('alerts a failed precheck with the retry, saying nothing travelled', () => {
    const tray = mount([], {})

    expect(tray.root.querySelector('[role=alert]')?.textContent).toContain(
      'Hochladen hat nicht geklappt. Es wurde kein Bild übertragen. Versuch es noch einmal.',
    )
    tray.press('Erneut versuchen')
    expect(tray.onRecheck).toHaveBeenCalled()
  })

  it('leaves out that nothing travelled once a picture has', () => {
    const tray = mount([row('a.jpg', 'done')], {})

    expect(tray.root.querySelector('[role=alert]')?.textContent).toContain('Hochladen hat nicht geklappt. Versuch es noch einmal.')
    expect(tray.root.textContent).not.toContain(de.media.nothingTransferred)
  })

  it('names a known precheck cause instead of the generic sentence', () => {
    const tray = mount([], { cause: 'Speicher nicht erreichbar. Später erneut versuchen.' })

    expect(tray.root.querySelector('[role=alert]')?.textContent).toContain('Speicher nicht erreichbar.')
    expect(tray.root.textContent).not.toContain(de.media.precheckFailed)
  })

  it('says how many landed and where a resumed one went', () => {
    const tray = mount([row('a.jpg', 'done'), row('b.jpg', 'done', { redirectedTo: 'Trauung' })])

    expect(tray.root.textContent).toContain('2 Bilder hochgeladen')
    expect(tray.root.textContent).toContain('in Trauung')
    expect(tray.root.querySelector('[role=progressbar]')).toBeNull()
  })
})
