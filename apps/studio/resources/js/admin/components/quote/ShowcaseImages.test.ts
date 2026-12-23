// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import de from '../../../locales/de.json'
import ShowcaseImages from './ShowcaseImages.vue'

const post = vi.hoisted(() => vi.fn())
vi.mock('@inertiajs/vue3', () => ({ router: { post } }))

describe('ShowcaseImages upload', () => {
  it('shows a refused upload at the field', async () => {
    let handled: unknown
    post.mockImplementation((_url, _data, options) => (handled = options.onHttpException({ status: 403 })))
    const root = document.createElement('div')
    const app = createApp({ render: () => h(ShowcaseImages, { base: '/x', count: 0 }) })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)

    const input = root.querySelector<HTMLInputElement>('input[type="file"]')!
    Object.defineProperty(input, 'files', { value: [new File(['x'], 'a.png', { type: 'image/png' })] })
    input.dispatchEvent(new Event('change'))
    await nextTick()

    expect(handled).toBe(false)
    expect(root.textContent).toContain(de.common.uploadForbidden)
    app.unmount()
  })
})
