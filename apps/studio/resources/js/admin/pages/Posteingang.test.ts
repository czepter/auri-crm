// @vitest-environment happy-dom
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Posteingang from './Posteingang.vue'
import meta from './Posteingang.stories'

type PostOptions = {
  preserveState?: boolean
  preserveScroll?: boolean
  onSuccess?: () => void
  onError?: (errors: Record<string, string>) => void
  onHttpException?: () => boolean
  onNetworkError?: () => boolean
  onCancel?: () => void
  onFinish?: () => void
}

const getMock = vi.hoisted(() => vi.fn())
const postMock = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../.storybook/inertia')
  return {
    ...inertia,
    router: {
      ...inertia.router,
      get: (url: string, data: unknown, options: unknown) => getMock(url, data, options),
      post: (url: string, data: unknown, options: unknown) => postMock(url, data, options),
    },
    usePage: () => ({
      url: '/posteingang',
      props: { auth: { user: { name: 'Christian Zepter' }, can: [] }, nav: {}, brand: 'Atelier Nordlicht', recent: [], errors: {} },
    }),
  }
})

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({
  default: { name: 'AdminLayout', template: '<div><slot /></div>' },
}))

vi.mock('@/admin/components/crm/StudioTaskCreateDialog.vue', () => ({
  default: { name: 'StudioTaskCreateDialog', template: '<div />' },
}))

vi.mock('@/admin/components/inbox/InboxTabs.vue', () => ({
  default: { name: 'InboxTabs', template: '<div />' },
}))

let app: ReturnType<typeof createApp> | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
  getMock.mockReset()
  postMock.mockReset()
})

const threadA = { ...meta.args.open!, origin: 'mail' }
const threadB = {
  ...threadA,
  id: 'th-rahn',
  subject: 'Ablauf Gut Basthorst',
  projectId: 'p-rahn',
  projectName: 'Rahn, Marie & Jonas',
  people: ['Marie Rahn', 'Christian Zepter'],
}

const baseProps = {
  ...meta.args,
  pending: meta.args.pending.map((row) => ({ ...row, reason: 'sender_not_participant' })),
}

const threadsById: Record<string, typeof threadA> = {
  'th-brandt': threadA,
  'th-rahn': threadB,
}

async function mountInbox() {
  const open = ref<typeof threadA | null>(threadA)
  const root = document.createElement('div')
  document.body.append(root)

  getMock.mockImplementation((_url: string, data: { unterhaltung?: string }) => {
    if (data?.unterhaltung && threadsById[data.unterhaltung]) {
      open.value = threadsById[data.unterhaltung]
    }
  })

  app = createApp({
    render: () => h(Posteingang, {
      ...baseProps,
      open: open.value,
    }),
  })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  await nextTick()

  return {
    root,
    open,
    textarea: () => root.querySelector('textarea') as HTMLTextAreaElement,
    submitButton: () => [...root.querySelectorAll('button[type="submit"]')].find((el) => el.textContent?.trim() === de.inbox.send) as HTMLButtonElement,
    form: () => root.querySelector('form') as HTMLFormElement,
    queueItem: (name: string) => [...root.querySelectorAll('a')].find((el) => el.textContent?.includes(name)) as HTMLAnchorElement,
    errorText: () => root.querySelector('[data-field][data-invalid] p')?.textContent?.trim() ?? null,
  }
}

async function typeInto(textarea: HTMLTextAreaElement, value: string) {
  textarea.value = value
  textarea.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

it('isolates reply drafts per thread and ignores clicking the active thread', async () => {
  const ui = await mountInbox()

  await typeInto(ui.textarea(), 'Entwurf für Brandt')

  ui.queueItem('Familie Brandt').click()
  await nextTick()
  expect(getMock).not.toHaveBeenCalled()

  ui.queueItem('Marie Rahn').click()
  await nextTick()
  expect(getMock).toHaveBeenCalledTimes(1)
  expect(ui.textarea().value).toBe('')

  await typeInto(ui.textarea(), 'Entwurf für Rahn')

  ui.queueItem('Familie Brandt').click()
  await nextTick()
  expect(ui.textarea().value).toBe('Entwurf für Brandt')

  ui.queueItem('Marie Rahn').click()
  await nextTick()
  expect(ui.textarea().value).toBe('Entwurf für Rahn')
})

it('clears only the sent thread draft on success when switching mid-send', async () => {
  const ui = await mountInbox()

  await typeInto(ui.textarea(), 'Antwort an Brandt')
  ui.form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await nextTick()

  expect(postMock).toHaveBeenCalledTimes(1)
  const [url, payload, options] = postMock.mock.calls[0] as [string, { body: string }, PostOptions]
  expect(url).toBe('/posteingang/unterhaltung/th-brandt/antwort')
  expect(payload).toEqual({ body: 'Antwort an Brandt' })
  expect(options.preserveState).toBe(true)
  expect(options.preserveScroll).toBe(true)
  expect(ui.submitButton().disabled).toBe(true)

  ui.queueItem('Marie Rahn').click()
  await nextTick()
  expect(ui.submitButton().disabled).toBe(false)
  await typeInto(ui.textarea(), 'Antwort an Rahn')

  options.onSuccess?.()
  options.onFinish?.()
  await nextTick()

  expect(ui.textarea().value).toBe('Antwort an Rahn')

  ui.queueItem('Familie Brandt').click()
  await nextTick()
  expect(ui.textarea().value).toBe('')
  expect(ui.submitButton().disabled).toBe(false)
})

it('preserves draft and scopes send errors to the failed thread only', async () => {
  const ui = await mountInbox()

  await typeInto(ui.textarea(), 'Fehlgeschlagener Text')
  ui.form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await nextTick()

  const [, , options] = postMock.mock.calls[0] as [string, { body: string }, PostOptions]

  ui.queueItem('Marie Rahn').click()
  await nextTick()

  expect(options.onHttpException?.()).toBe(false)
  options.onFinish?.()
  await nextTick()

  expect(ui.errorText()).toBeNull()

  ui.queueItem('Familie Brandt').click()
  await nextTick()
  expect(ui.textarea().value).toBe('Fehlgeschlagener Text')
  expect(ui.errorText()).toBe(de.inbox.sendFailed)

  ui.form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await nextTick()
  const [, , secondOptions] = postMock.mock.calls[1] as [string, { body: string }, PostOptions]
  secondOptions.onError?.({ body: 'Nachricht zu lang' })
  secondOptions.onFinish?.()
  await nextTick()

  expect(ui.textarea().value).toBe('Fehlgeschlagener Text')
  expect(ui.errorText()).toBe('Nachricht zu lang')

  ui.form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await nextTick()
  const [, , thirdOptions] = postMock.mock.calls[2] as [string, { body: string }, PostOptions]
  expect(thirdOptions.onNetworkError?.()).toBe(false)
  thirdOptions.onFinish?.()
  await nextTick()

  expect(ui.textarea().value).toBe('Fehlgeschlagener Text')
  expect(ui.errorText()).toBe(de.inbox.sendFailed)
})
