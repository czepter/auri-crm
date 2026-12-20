// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import HoldToConfirm from './HoldToConfirm.vue'

afterEach(() => {
  vi.useRealTimers()
  document.body.innerHTML = ''
})

function mount(onConfirm: () => void) {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({ render: () => h(HoldToConfirm, { onConfirm }, () => de.common.delete) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  return root.querySelector('button')!
}

const press = (button: HTMLButtonElement, type: string) =>
  button.dispatchEvent(new PointerEvent(type, { button: 0, bubbles: true }))

it('names the hold when a click lets go early, and confirms only on a full hold', async () => {
  vi.useFakeTimers()
  const onConfirm = vi.fn()
  const button = mount(onConfirm)

  press(button, 'pointerdown')
  press(button, 'pointerup')
  await nextTick()

  expect(onConfirm).not.toHaveBeenCalled()
  expect(button.textContent).toContain(de.common.holdToConfirm)

  vi.advanceTimersByTime(2000)
  await nextTick()
  expect(button.textContent).toContain(de.common.delete)

  press(button, 'pointerdown')
  vi.advanceTimersByTime(2000)
  expect(onConfirm).toHaveBeenCalledOnce()
})
