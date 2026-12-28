// @vitest-environment happy-dom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import {
  SlideOver,
  SlideOverBody,
  SlideOverContent,
  SlideOverDescription,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
  SlideOverTrigger,
} from '.'

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 20))
  await nextTick()
}

describe('SlideOver', () => {
  let app: ReturnType<typeof createApp> | undefined

  afterEach(() => {
    app?.unmount()
    document.body.innerHTML = ''
  })

  function mount(component: ReturnType<typeof defineComponent>) {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp(component)
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(root)
    return root
  }

  it('opens with dialog semantics, traps focus inside, closes on Escape and returns focus to the trigger', async () => {
    const root = mount(
      defineComponent({
        components: {
          SlideOver,
          SlideOverTrigger,
          SlideOverContent,
          SlideOverHeader,
          SlideOverTitle,
          SlideOverDescription,
          SlideOverBody,
          SlideOverFooter,
        },
        template: `
          <SlideOver>
            <SlideOverTrigger as-child>
              <button type="button" data-test="open">Erinnern</button>
            </SlideOverTrigger>
            <SlideOverContent>
              <SlideOverHeader>
                <SlideOverTitle>Zahlung erinnern</SlideOverTitle>
                <SlideOverDescription>Anzahlung zu RE-2026-14</SlideOverDescription>
              </SlideOverHeader>
              <SlideOverBody>
                <button type="button" data-test="inside">Text bearbeiten</button>
              </SlideOverBody>
              <SlideOverFooter>
                <button type="button" data-test="send">Senden</button>
              </SlideOverFooter>
            </SlideOverContent>
          </SlideOver>
        `,
      }),
    )

    const opener = root.querySelector<HTMLButtonElement>('[data-test="open"]')!
    opener.focus()
    opener.click()
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')
    expect(dialog).not.toBeNull()
    expect(dialog!.getAttribute('aria-modal')).toBe('true')
    expect(dialog!.getAttribute('aria-labelledby')).toBeTruthy()
    expect(dialog!.getAttribute('aria-describedby')).toBeTruthy()
    expect(dialog!.contains(document.activeElement)).toBe(true)

    // Background root is hidden from assistive tech while slide-over is open.
    expect(root.getAttribute('aria-hidden')).toBe('true')

    // Tabbing at the end of the focusable elements stays trapped inside the slide-over.
    const sendBtn = dialog!.querySelector<HTMLButtonElement>('[data-test="send"]')!
    sendBtn.focus()
    sendBtn.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }))
    await settle()
    expect(dialog!.contains(document.activeElement)).toBe(true)

    // Escape closes the slide-over and returns focus to the opener.
    dialog!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await settle()

    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it('returns focus to the list row button when controlled via v-model:open without SlideOverTrigger', async () => {
    const root = mount(
      defineComponent({
        components: {
          SlideOver,
          SlideOverContent,
          SlideOverHeader,
          SlideOverTitle,
          SlideOverDescription,
          SlideOverBody,
        },
        setup() {
          const open = ref(false)
          return { open }
        },
        template: `
          <div>
            <button type="button" data-test="row" @click="open = true">Fall öffnen</button>
            <SlideOver v-model:open="open">
              <SlideOverContent>
                <SlideOverHeader>
                  <SlideOverTitle>Falldetails</SlideOverTitle>
                  <SlideOverDescription>Offene Rate</SlideOverDescription>
                </SlideOverHeader>
                <SlideOverBody>
                  <button type="button" data-test="action">Aktion</button>
                </SlideOverBody>
              </SlideOverContent>
            </SlideOver>
          </div>
        `,
      }),
    )

    const rowButton = root.querySelector<HTMLButtonElement>('[data-test="row"]')!
    rowButton.focus()
    rowButton.click()
    await settle()

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    expect(dialog).not.toBeNull()
    expect(dialog.contains(document.activeElement)).toBe(true)

    const backButton = dialog.querySelector<HTMLButtonElement>('[data-slot="slide-over-back"]')!
    expect(backButton).not.toBeNull()
    backButton.click()
    await settle()

    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(document.activeElement).toBe(rowButton)
  })
})
