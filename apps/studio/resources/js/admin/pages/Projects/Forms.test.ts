// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { header } from '../__stories__/fixtures'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import Forms from './Forms.vue'

type Options = {
  onSuccess: () => void
  onHttpException: () => boolean
  onNetworkError: () => boolean
}

const sent: { url: string; data: unknown; options: Options; form: { processing: boolean } }[] = []
const apps: App[] = []

vi.mock('@inertiajs/vue3', async () => ({
  ...(await import('../../../../../.storybook/inertia')),
  useForm: (initial: Record<string, unknown>) => {
    let transform = (data: unknown) => data
    const form = reactive({
      ...structuredClone(initial),
      errors: {} as Record<string, string>,
      processing: false,
      reset: () => {},
      clearErrors: () => {
        form.errors = {}
      },
      setError: (key: string, message: string) => {
        form.errors = { ...form.errors, [key]: message }
      },
      transform: (callback: typeof transform) => {
        transform = callback
        return form
      },
      patch: (url: string, options: Options) => {
        form.processing = true
        sent.push({ url, data: transform(form), options, form })
      },
    })

    return form
  },
}))
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  sent.length = 0
})

const field = (id: string, currentAnswer: string | null) => ({
  id,
  label: `Frage ${id}`,
  type: 'text',
  typeLabel: 'Freitext',
  required: false,
  help: null,
  options: null,
  currentAnswer,
  answeredAt: currentAnswer === null ? null : '2026-08-14T19:22:00+02:00',
  groupPhotos: null,
  fileFormats: null,
  fileMaxSize: null,
  fileMultiple: false,
  files: [],
})

const settle = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
}

const button = (text: string) =>
  [...document.querySelectorAll<HTMLElement>('button, a')].find((el) => el.textContent?.trim() === text)!

const textareas = () => [...document.querySelectorAll('textarea')]

async function type(index: number, value: string) {
  const textarea = textareas()[index]
  textarea.value = value
  textarea.dispatchEvent(new Event('input'))
  await settle()
}

async function click(text: string) {
  button(text).click()
  await settle()
}

async function mount(formTemplates: { value: string; label: string }[] = [], ids = ['fi-1']) {
  setPage({})
  const root = document.createElement('div')
  document.body.append(root)
  const instances = ids.map((id) => ({
    id,
    name: 'Ablauf',
    sourceTemplateName: null,
    updatedAt: '2026-08-20T17:40:00+02:00',
    sharedAt: null,
    closedAt: null,
    shareUrl: null,
    fields: [field(`${id === 'fi-1' ? '' : id}a`, 'Strand'), field(`${id === 'fi-1' ? '' : id}b`, null)],
  }))
  const app = createApp({
    render: () =>
      h(Forms, {
        header: { ...header, canManageForms: true },
        formInstances: instances,
        formTemplates,
        fieldTypes: [],
      }),
  })
  Object.assign(app.config.globalProperties, { $page: usePage() })
  app
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  apps.push(app)
  await settle()
}

it('reads answers as text and opens fields only on edit', async () => {
  await mount()

  expect(document.querySelectorAll('.surface-card :is(textarea, input)')).toHaveLength(0)
  expect(document.body.textContent).toContain('Strand')
  expect(document.body.textContent).toContain(de.formInstances.noAnswer)

  await click(de.formInstances.edit)

  expect(textareas().map((t) => t.value)).toEqual(['Strand', ''])
})

it('sends only changed answers and keeps the typed text when saving fails', async () => {
  await mount()
  await click(de.formInstances.edit)
  await type(1, 'Stadt')
  await click(de.common.save)

  expect(sent[0].url).toBe('/frageboegen/fi-1/antworten')
  expect(sent[0].data).toEqual({ answers: { b: 'Stadt' } })
  const save = [...document.querySelectorAll('button')].find((el) => el.textContent?.includes(de.common.save))!
  expect(save.disabled).toBe(true)

  for (const fail of [sent[0].options.onHttpException, sent[0].options.onNetworkError]) {
    expect(fail()).toBe(false)
    await settle()
    expect(document.querySelector('[role=alert]')?.textContent).toBe(de.common.savingError)
    expect(textareas()[1].value).toBe('Stadt')
  }
})

it('returns to the old text on cancel', async () => {
  await mount()
  await click(de.formInstances.edit)
  await type(0, 'Wald')
  await click(de.common.cancel)

  expect(textareas()).toHaveLength(0)
  expect(document.body.textContent).toContain('Strand')
  expect(document.body.textContent).not.toContain('Wald')

  await click(de.formInstances.edit)

  expect(textareas()[0].value).toBe('Strand')
  expect(sent).toHaveLength(0)
})

it('puts the tab actions below the tabs', async () => {
  await mount([{ value: 't-1', label: 'Ablauf' }])

  const tabs = document.querySelector(`nav a[href="${header.tabs[0].href}"]`)!
  for (const text of [de.formInstances.send, de.formInstances.startBlank]) {
    expect(tabs.compareDocumentPosition(button(text)) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  }
})

const card = (index: number) => document.querySelectorAll<HTMLElement>('section.surface-card')[index]
const inCard = (text: string, index = 1) =>
  [...card(index).querySelectorAll('button')].find((el) => el.textContent?.trim() === text)!

async function press(text: string, index = 1) {
  const el = inCard(text, index)
  el.focus()
  el.click()
  await settle()
}

async function changeAndSave() {
  await mount([], ['fi-1', 'fi-2'])
  await press(de.formInstances.edit)
  await type(0, 'Stadt')
  await press(de.common.save)
}

async function finish(callback: 'onSuccess' | 'onHttpException') {
  sent[0].options[callback]()
  sent[0].form.processing = false
  await settle()
}

it('focuses the first answer field on open', async () => {
  await mount([], ['fi-1', 'fi-2'])
  await press(de.formInstances.edit)

  expect(document.activeElement).toBe(card(1).querySelector('textarea'))
})

it('returns focus to the opener on cancel', async () => {
  await mount([], ['fi-1', 'fi-2'])
  await press(de.formInstances.edit)
  await press(de.common.cancel)

  expect(document.activeElement).toBe(inCard(de.formInstances.edit))
})

it('returns focus to the opener after saving', async () => {
  await changeAndSave()
  await finish('onSuccess')

  expect(document.activeElement).toBe(inCard(de.formInstances.edit))
})

it('puts focus back on save after a failed save', async () => {
  await changeAndSave()
  // happy-dom keeps focus on a disabled button; browsers drop it.
  card(1).querySelector('textarea')!.focus()
  card(1).querySelector('textarea')!.blur()
  expect(document.activeElement).toBe(document.body)
  await finish('onHttpException')

  expect(document.activeElement).toBe(inCard(de.common.save))
})

it('leaves focus in another card when a save finishes', async () => {
  await mount([], ['fi-1', 'fi-2'])
  await press(de.formInstances.edit, 0)
  await press(de.formInstances.edit)
  await type(2, 'Stadt')
  await press(de.common.save)
  const other = card(0).querySelector('textarea')!
  other.focus()
  await finish('onSuccess')

  expect(card(1).querySelector('textarea')).toBeNull()
  expect(document.activeElement).toBe(other)
})
