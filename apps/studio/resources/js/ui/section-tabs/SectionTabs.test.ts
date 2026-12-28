// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, nextTick, ref } from 'vue'
import { SectionTabs } from '.'

vi.mock('@inertiajs/vue3', () => ({
  Link: defineComponent({
    props: { href: { type: String, required: true } },
    template: '<a :href="href"><slot /></a>',
  }),
}))

describe('SectionTabs', () => {
  let app: ReturnType<typeof createApp> | undefined

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
  })

  function mount(component: ReturnType<typeof defineComponent>) {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(component)
    app.mount(root)
    return root
  }

  it('renders underlined tablist buttons with roving tabindex and arrow/Home/End keyboard navigation', async () => {
    const current = ref('new')
    const root = mount(
      defineComponent({
        components: { SectionTabs },
        setup() {
          const tabs = [
            { key: 'new', label: 'Noch nie gebucht' },
            { key: 'disabled', label: 'Gesperrt', disabled: true },
            { key: 'active', label: 'Laufend', count: 3 },
            { key: 'done', label: 'Abgeschlossen', count: 0 },
          ]
          return { current, tabs }
        },
        template: '<SectionTabs v-model="current" :tabs="tabs" aria-label="Begrüßung" />',
      }),
    )

    const tablist = root.querySelector('[role="tablist"]')!
    expect(tablist.getAttribute('aria-label')).toBe('Begrüßung')

    const buttons = [...root.querySelectorAll<HTMLButtonElement>('[role="tab"]')]
    expect(buttons).toHaveLength(4)
    expect(buttons[0].getAttribute('aria-selected')).toBe('true')
    expect(buttons[0].tabIndex).toBe(0)
    expect(buttons[2].tabIndex).toBe(-1)
    expect(buttons[2].textContent).toContain('3')
    expect(buttons[3].textContent).not.toContain('0')
    expect(tablist.textContent).not.toContain('·')

    // ArrowRight skips disabled tab and selects 'active'
    buttons[0].focus()
    buttons[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }))
    await nextTick()
    expect(current.value).toBe('active')
    expect(document.activeElement).toBe(buttons[2])

    // End jumps to last enabled tab
    buttons[2].dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true }))
    await nextTick()
    expect(current.value).toBe('done')
    expect(document.activeElement).toBe(buttons[3])

    // ArrowRight wraps back to first enabled tab
    buttons[3].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }))
    await nextTick()
    expect(current.value).toBe('new')
    expect(document.activeElement).toBe(buttons[0])

    // ArrowLeft wraps to last enabled tab
    buttons[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft', bubbles: true }))
    await nextTick()
    expect(current.value).toBe('done')

    // Home jumps to first enabled tab
    buttons[3].dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true }))
    await nextTick()
    expect(current.value).toBe('new')
  })

  it('renders link navigation with aria-current on the active tab', () => {
    const root = mount(
      defineComponent({
        components: { SectionTabs },
        setup() {
          const tabs = [
            { key: 'overview', label: 'Überblick', href: '/projekte/1' },
            { key: 'shoots', label: 'Termine', href: '/projekte/1/termine', count: 2 },
          ]
          return { tabs }
        },
        template: '<SectionTabs :tabs="tabs" active="shoots" aria-label="Projektbereiche" />',
      }),
    )

    const nav = root.querySelector('nav')!
    expect(nav.getAttribute('aria-label')).toBe('Projektbereiche')
    const links = [...nav.querySelectorAll('a')]
    expect(links[0].getAttribute('aria-current')).toBeNull()
    expect(links[1].getAttribute('aria-current')).toBe('page')
    expect(links[1].textContent).toContain('2')
  })
})
