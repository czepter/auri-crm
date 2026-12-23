// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import de from '@/locales/de.json'
import ImportDeleteDialog from './ImportDeleteDialog.vue'

const router = vi.hoisted(() => ({ delete: vi.fn() }))
vi.mock('@inertiajs/vue3', () => ({ router }))

type Target = InstanceType<typeof ImportDeleteDialog>['$props']['modelValue']

const invoice: Target = { url: '/rechnungen/1/hochgeladen', kind: 'invoice', number: 'R-7', hasFile: true }

const settle = async () => {
  await new Promise((resolve) => setTimeout(resolve, 10))
  await nextTick()
}

const dialog = () => document.querySelector<HTMLElement>('[role="alertdialog"]')
const button = (label: string) => [...dialog()!.querySelectorAll('button')].find((node) => node.textContent?.trim() === label)!
const description = () => document.getElementById(dialog()!.getAttribute('aria-describedby')!)!.textContent!.trim()

function mount() {
  const target = ref<Target>(null)
  const app = createApp(() => [
    h(DropdownMenu, null, () => [
      h(DropdownMenuTrigger, { id: 'trigger' }, () => 'Mehr'),
      h(DropdownMenuContent, null, () => h(DropdownMenuItem, { onSelect: () => (target.value = invoice) }, () => 'Weg')),
    ]),
    h(ImportDeleteDialog, { modelValue: target.value, 'onUpdate:modelValue': (value: Target) => (target.value = value) }),
  ])
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(document.body.appendChild(document.createElement('div')))
  return { app, target }
}

async function openFromMenu() {
  const trigger = document.getElementById('trigger')!
  trigger.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
  await settle()
  document.querySelector<HTMLElement>('[role="menuitem"]')!.click()
  await settle()
}

describe('ImportDeleteDialog', () => {
  let app: ReturnType<typeof mount>['app']

  afterEach(() => {
    app.unmount()
    document.body.innerHTML = ''
    router.delete.mockClear()
  })

  it('sends nothing on opening, cancel or Escape and returns focus to the menu trigger', async () => {
    ({ app } = mount())
    const leave = [
      () => button(de.common.cancel).click(),
      () => document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })),
    ]

    for (const close of leave) {
      await openFromMenu()
      expect(dialog()).not.toBeNull()
      close()
      await settle()
      expect(dialog()).toBeNull()
      expect(document.activeElement?.id).toBe('trigger')
    }

    expect(router.delete).not.toHaveBeenCalled()
  })

  it('sends one DELETE on confirm, however often it is pressed', async () => {
    ({ app } = mount())
    await openFromMenu()

    const confirm = button(de.common.delete)
    confirm.click()
    confirm.click()

    expect(router.delete).toHaveBeenCalledTimes(1)
    expect(router.delete.mock.calls[0][0]).toBe(invoice.url)
  })

  it('names what goes with the record', async () => {
    const mounted = mount()
    app = mounted.app
    const cases: [Target, string, string][] = [
      [invoice, 'Rechnung R-7 löschen?', 'Die Rechnung und die hochgeladene Datei werden gelöscht.'],
      [{ ...invoice, hasNotes: true }, 'Rechnung R-7 löschen?', 'Die Rechnung, ihre Gutschriften und die hochgeladenen Dateien werden gelöscht.'],
      [{ ...invoice, kind: 'quote', number: 'A-2', hasFile: false }, 'Angebot A-2 löschen?', 'Das Angebot wird gelöscht.'],
      [{ ...invoice, kind: 'creditNote', number: 'G-3' }, 'Gutschrift G-3 löschen?', 'Die Gutschrift und die hochgeladene Datei werden gelöscht.'],
    ]

    for (const [target, title, body] of cases) {
      mounted.target.value = target
      await settle()
      expect(dialog()!.textContent).toContain(title)
      expect(description()).toBe(`${body} Das lässt sich nicht rückgängig machen.`)
    }
  })
})
