// @vitest-environment happy-dom
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it } from 'vitest'
import de from '../../../locales/de.json'
import WorkflowCanvas from './WorkflowCanvas.vue'

const apps: { unmount: () => void }[] = []
afterEach(() => apps.splice(0).forEach((app) => app.unmount()))

// happy-dom lays nothing out: the canvas is 0 px wide and opens at its 50 % floor.
async function mount() {
  const panelOpen = ref(false)
  const host = document.createElement('div')
  document.body.append(host)
  const app = createApp({
    render: () =>
      h(WorkflowCanvas, { panelOpen: panelOpen.value }, { default: () => h('article', { 'data-node-id': 'start', tabindex: 0 }, 'Auslöser'), panel: () => h('aside', 'Panel') }),
  }).use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(host)
  apps.push(app)
  await nextTick()
  const stage = host.querySelector<HTMLElement>('[data-canvas-stage]')!
  return { host, stage, panelOpen }
}

it('scales only the chain, the toolbar and panel stay outside it', async () => {
  const { host, stage, panelOpen } = await mount()
  panelOpen.value = true
  await nextTick()
  expect(stage.contains(host.querySelector('[data-canvas-toolbar]'))).toBe(false)
  expect(stage.contains(host.querySelector('aside'))).toBe(false)
  expect(stage.contains(host.querySelector('article'))).toBe(true)
})

it('zooms in 25 % steps and announces the value', async () => {
  const { host, stage } = await mount()
  const percent = host.querySelector('[aria-live="polite"]')!
  expect(percent.textContent).toBe('50 %')
  host.querySelector<HTMLButtonElement>('[aria-label="Vergrößern"]')!.click()
  await nextTick()
  expect(percent.textContent).toBe('75 %')
  expect(stage.style.transform).toContain('scale(0.75)')
})

it('leaves the chain where it is when the panel opens and closes', async () => {
  const { stage, panelOpen } = await mount()
  const before = stage.style.transform
  panelOpen.value = true
  await nextTick()
  expect(stage.style.transform).toBe(before)
  panelOpen.value = false
  await nextTick()
  expect(stage.style.transform).toBe(before)
})

it('pans with the arrow keys', async () => {
  const { stage } = await mount()
  const before = stage.style.transform
  window.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft' }))
  await nextTick()
  expect(stage.style.transform).not.toBe(before)
})
