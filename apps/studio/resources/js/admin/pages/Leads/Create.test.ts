// @vitest-environment happy-dom
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, type App } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { router } from '../../../../../.storybook/inertia'
import { channels, presets, sources, types } from '../__stories__/fixtures'
import Create from './Create.vue'

type PostOptions = {
  onSuccess: (page: { flash: Record<string, string> }) => void
  onError: (errors: Record<string, string>) => void
  onHttpException: (response: { status: number }) => boolean
}

const posts: { url: string; data: Record<string, unknown>; options: PostOptions }[] = []
const forms = vi.hoisted(() => [] as { setError(key: string, message: string): void }[])

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')

  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data) as ReturnType<typeof inertia.useForm> & Record<string, unknown>
      let transform = (value: Record<string, unknown>) => value

      form.transform = ((callback: typeof transform) => {
        transform = callback
        return form
      }) as never
      form.post = ((url: string, options: PostOptions) => {
        form.processing = true
        posts.push({ url, data: transform(form.data()), options })
      }) as never

      form.clearErrors = ((...fields: string[]) => {
        form.errors = fields.length ? Object.fromEntries(Object.entries(form.errors).filter(([key]) => !fields.includes(key))) : {}
      }) as never
      forms.push(form as never)
      return form
    },
  }
})
vi.mock('@/admin/layouts/AdminLayout.vue', () => ({
  default: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
}))
vi.mock('vue-sonner', () => ({ toast: { success: vi.fn() } }))

const owner = { id: 'c-1', name: 'Elisabeth Zeller', email: 'e.zeller@example.de', phone: null, projectCount: 1 }
let before: (event: { detail: { visit: { method: string; url: URL } } }) => boolean
let success: () => void

beforeEach(() => {
  posts.length = 0
  history.replaceState(null, '', '/anfragen/neu')
  vi.spyOn(router, 'on').mockImplementation(((name: string, handler: typeof before) => {
    if (name === 'before') before = handler
    if (name === 'success') success = handler as never
    return () => {}
  }) as never)
  vi.stubGlobal('fetch', vi.fn(async (input: string) =>
    new Response(JSON.stringify(String(input).startsWith('/kontakte/suche') ? { contacts: [owner] } : { conflicts: [] })),
  ))
})

afterEach(() => {
  history.replaceState(null, '', '/')
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

const settle = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
}

const apps: App[] = []

function mount() {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(Create, { date: null, types, sources, channels, presets, fieldsByType: {} }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  apps.push(app)
  return settle()
}

const button = (text: string) =>
  [...document.querySelectorAll<HTMLButtonElement>('button')].find((el) => el.textContent?.trim() === text)!

const heading = () => document.querySelector('h2')!.textContent!.trim()

const field = (label: string) => {
  const id = [...document.querySelectorAll('label')].find((el) => el.textContent?.trim() === label)!.htmlFor
  return document.getElementById(id) as HTMLInputElement
}

async function type(input: HTMLInputElement, value: string) {
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await settle()
}

async function click(text: string) {
  button(text).click()
  await settle()
}

async function toStepThree() {
  await click(de.leads.contactNew)
  await type(field(de.leads.name), 'Viola Neumann')
  await click(de.leads.next)
  await click(de.leads.next)
}

it('keeps what was typed when moving back and forth', async () => {
  await mount()
  await click(de.leads.contactNew)
  await type(field(de.leads.name), 'Viola Neumann')
  await click(de.leads.next)

  expect(heading()).toBe(de.leads.stepDate)
  expect(document.activeElement).toBe(document.querySelector('h2'))
  await type(field(de.project.venueCity), 'Lübeck')

  await click(de.common.back)
  expect(heading()).toBe(de.leads.contact)
  expect(field(de.leads.name).value).toBe('Viola Neumann')

  await click(de.leads.next)
  expect(field(de.project.venueCity).value).toBe('Lübeck')
})

it('keeps what was typed when Inertia mounts the page afresh for the back button', async () => {
  await mount()
  await click(de.leads.contactNew)
  await type(field(de.leads.name), 'Viola Neumann')
  await click(de.leads.next)
  await type(field(de.project.venueCity), 'Lübeck')

  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  await mount()

  expect(heading()).toBe(de.leads.stepDate)
  expect(field(de.project.venueCity).value).toBe('Lübeck')
  history.replaceState(null, '', '/anfragen/neu')
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  await mount()
  expect(heading()).toBe(de.leads.contact)
  expect(field(de.leads.name).value).toBe('Viola Neumann')
})

const names = () =>
  [...document.querySelectorAll('label')].filter((el) => el.textContent?.trim() === de.leads.name).map((el) => (document.getElementById(el.htmlFor) as HTMLInputElement).value)

const removeButton = (label: string) => document.querySelector<HTMLButtonElement>(`button[aria-label="${label}"]`)!

it('removes a person added by mistake, so the step can be left', async () => {
  await mount()
  await click(de.leads.contactNew)
  await type(field(de.leads.name), 'Viola Neumann')
  await click(de.leads.addPerson)
  await click(de.leads.next)
  expect(heading()).toBe(de.leads.contact)

  removeButton(de.leads.removePersonN.replace('{n}', '1')).click()
  await settle()
  expect(document.activeElement).toBe(button(de.leads.addPerson))

  await click(de.leads.next)
  expect(heading()).toBe(de.leads.stepDate)
})

it('removes exactly the middle person and moves the errors with the others', async () => {
  await mount()
  await click(de.leads.contactNew)
  await type(field(de.leads.name), 'Viola Neumann')
  for (const name of ['Ruben Falk', 'Mia Ost', 'Jonas Brandt']) {
    await click(de.leads.addPerson)
    const inputs = [...document.querySelectorAll('label')].filter((el) => el.textContent?.trim() === de.leads.email)
    const row = inputs.at(-1)!.closest('[data-field]')!.parentElement!
    await type(row.querySelector('input[type=text]')!, name)
  }
  await click(de.leads.next)
  await click(de.leads.next)
  await click(de.leads.submit)
  forms.at(-1)!.setError('people.1.email', 'Fehler bei Mia')
  forms.at(-1)!.setError('people.2.email', 'Fehler bei Jonas')
  posts[0].options.onError({ 'people.1.email': 'Fehler bei Mia', 'people.2.email': 'Fehler bei Jonas' })
  await settle()

  removeButton(de.leads.removePerson.replace('{name}', 'Mia Ost')).click()
  await settle()

  expect(names()).toEqual(['Viola Neumann', 'Ruben Falk', 'Jonas Brandt'])
  expect(document.body.textContent).not.toContain('Fehler bei Mia')
  const jonas = [...document.querySelectorAll<HTMLInputElement>('input[type=text]')].find((el) => el.value === 'Jonas Brandt')!
  expect(jonas.closest('[data-field]')!.parentElement!.textContent).toContain('Fehler bei Jonas')
})

it('checks only the step on screen and focuses what blocks it', async () => {
  await mount()
  await click(de.leads.next)

  expect(heading()).toBe(de.leads.contact)
  expect(document.body.textContent).toContain(de.leads.contactMissing)

  await click(de.leads.contactNew)
  await type(field(de.leads.name), 'Viola Neumann')
  await click(de.leads.next)
  await type(field(de.leads.projectName), '')
  await click(de.leads.next)

  expect(heading()).toBe(de.leads.stepDate)
  expect(document.activeElement).toBe(field(de.leads.projectName))
})

it('opens the step a server error belongs to', async () => {
  await mount()
  await toStepThree()
  await click(de.leads.submit)

  posts[0].options.onError({ 'people.0.name': 'Pflichtfeld' })
  await settle()

  expect(heading()).toBe(de.leads.contact)
})

it('sends once, however often the buttons are pressed', async () => {
  await mount()
  await toStepThree()
  button(de.leads.submit).click()
  button(de.leads.submitAndNext).click()
  await settle()

  expect(posts).toHaveLength(1)
  expect(button(de.leads.submitting).disabled).toBe(true)
})

it('starts the next inquiry empty, keeping source and channel', async () => {
  const { toast } = await import('vue-sonner')
  await mount()
  await toStepThree()
  document.querySelector<HTMLInputElement>(`input[type=radio][value="${sources[0].value}"]`)!.click()
  await settle()
  await click(de.leads.submitAndNext)

  expect(posts[0].data).toMatchObject({ next: true, contact_name: 'Viola Neumann', source: sources[0].value })

  posts[0].options.onSuccess({ flash: { captured: 'case-1' } })
  await settle()

  expect(heading()).toBe(de.leads.contact)
  await click(de.leads.contactNew)
  expect(field(de.leads.name).value).toBe('')
  await type(field(de.leads.name), 'Chris Neumann')
  await click(de.leads.next)
  await click(de.leads.next)
  expect(document.querySelector<HTMLInputElement>(`input[type=radio][value="${sources[0].value}"]`)!.checked).toBe(true)
  expect(toast.success).toHaveBeenCalledWith(de.leads.captured, expect.objectContaining({ action: expect.objectContaining({ label: de.leads.openCaptured }) }))
})

it('puts the address on step 1 after "Anlegen und nächste", even under a late reload', async () => {
  await mount()
  await toStepThree()
  await click(de.leads.submitAndNext)
  posts[0].options.onSuccess({ flash: { captured: 'case-1' } })
  await settle()

  // What router.reload does when it was sent from #schritt-3 and answers now.
  history.replaceState(history.state, '', '/anfragen/neu#schritt-3')
  success()
  expect(location.hash).toBe('')

  await toStepThree()
  history.back()
  await settle()
  expect(heading()).toBe(de.leads.stepDate)
  history.back()
  await settle()
  expect(heading()).toBe(de.leads.contact)
  expect(location.hash).toBe('')
  expect(field(de.leads.name).value).toBe('Viola Neumann')
  expect(posts).toHaveLength(1)
})

it('keeps the focus on "Ändern" once a found contact is chosen', async () => {
  await mount()
  await type(field(de.leads.contactSearch), 'Zeller')
  await new Promise((resolve) => setTimeout(resolve, 300))
  await settle()

  await click(owner.name + owner.email)
  expect(document.activeElement).toBe(button(de.common.edit))
})

it('moves the focus to "Erneut versuchen" when the server fails', async () => {
  await mount()
  await toStepThree()
  await click(de.leads.submit)
  posts[0].options.onHttpException({ status: 500 })
  await settle()

  expect(document.activeElement).toBe(button(de.leads.retry))
  expect(document.activeElement!.closest('[role=alert]')!.textContent).toContain(de.leads.failed)
})

it('shows existing contacts to a new one before it is created', async () => {
  await mount()
  await click(de.leads.contactNew)
  await type(field(de.leads.email), owner.email)
  await new Promise((resolve) => setTimeout(resolve, 300))
  await settle()

  expect(document.body.textContent).toContain(`Diese E-Mail gehört zu ${owner.name}.`)

  await click(de.leads.contactTake)
  expect(document.body.textContent).toContain(owner.email)
  expect(document.body.textContent).not.toContain(de.leads.contactTake)
})

it('asks before leaving with inputs', async () => {
  const visit = vi.spyOn(router, 'visit')
  await mount()
  const away = { detail: { visit: { method: 'get', url: new URL('http://localhost/anfragen') } } }

  expect(before(away)).toBe(true)

  await click(de.leads.contactNew)
  expect(before(away)).toBe(false)
  await settle()

  expect(document.querySelector('[role=alertdialog]')!.textContent).toContain(de.leads.leaveBody)
  await click(de.leads.discard)
  expect(visit).toHaveBeenCalledWith('http://localhost/anfragen')
})
