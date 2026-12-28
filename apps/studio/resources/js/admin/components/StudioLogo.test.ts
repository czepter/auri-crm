// @vitest-environment happy-dom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, nextTick } from 'vue'
import StudioLogo from './StudioLogo.vue'

describe('StudioLogo', () => {
  let app: ReturnType<typeof createApp> | undefined

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
  })

  function mount(props: Record<string, unknown>) {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(StudioLogo, props)
    app.mount(root)
    return root
  }

  it('renders the uppercase studio initial when no logoUrl is provided', () => {
    const root = mount({ name: 'Nordlicht Fotografie' })
    const logo = root.querySelector('[data-slot="studio-logo"]')!
    expect(logo.tagName).toBe('SPAN')
    expect(logo.textContent?.trim()).toBe('N')
  })

  it('falls back to S for an empty name', () => {
    const root = mount({ name: '   ' })
    expect(root.querySelector('[data-slot="studio-logo"]')?.textContent?.trim()).toBe('S')
  })

  it('renders an image when logoUrl is provided and falls back to initial on load error', async () => {
    const root = mount({ name: 'Nordlicht Fotografie', logoUrl: '/einstellungen/logo' })
    const img = root.querySelector('img[data-slot="studio-logo"]')!
    expect(img).not.toBeNull()
    expect(img.getAttribute('src')).toBe('/einstellungen/logo')

    img.dispatchEvent(new Event('error'))
    await nextTick()

    const fallback = root.querySelector('[data-slot="studio-logo"]')!
    expect(fallback.tagName).toBe('SPAN')
    expect(fallback.textContent?.trim()).toBe('N')
  })
})
