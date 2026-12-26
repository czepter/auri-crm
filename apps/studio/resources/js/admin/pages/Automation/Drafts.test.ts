// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import Drafts from './Drafts.vue'

type Options = { onSuccess?: () => void; onError?: () => void }
type Sent = { url: string; options: Options; data?: unknown; fail?: (errors: Record<string, string>) => void }

const sent = vi.hoisted(() => [] as Sent[])

vi.mock('@inertiajs/vue3', async () => {
  const actual = await import('../../../../../.storybook/inertia')
  const { reactive } = await import('vue')

  return {
    ...actual,
    router: { ...actual.router, post: (url: string, _data: unknown, options: Options) => sent.push({ url, options }) },
    useForm: (initial: Record<string, unknown>) => {
      let defaults = initial
      let transform = (data: Record<string, unknown>): unknown => data
      const form = reactive({
        ...initial,
        errors: {},
        processing: false,
        defaults: (values: Record<string, unknown>) => (defaults = values),
        reset: () => Object.assign(form, defaults),
        clearErrors: () => (form.errors = {}),
        transform: (callback: typeof transform) => {
          transform = callback
          return form
        },
        post: (url: string, options: Options) =>
          sent.push({
            url,
            options,
            data: transform(Object.fromEntries(Object.keys(initial).map((key) => [key, (form as Record<string, unknown>)[key]]))),
            fail: (errors) => {
              form.errors = errors
              options.onError?.()
            },
          }),
      })

      return form
    },
  }
})
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

const draft = (id: string, source: 'workflow' | 'reminder' = 'workflow') => ({
  id,
  source,
  workflow: 'Anfrage',
  channel: 'mail',
  subject: `Betreff ${id}`,
  body: `Text ${id}`,
  to: `Kunde ${id}`,
  addresses: `${id}@example.de`,
  caseName: null,
  caseHref: null,
  createdAt: '2026-12-19T09:00:00+01:00',
  stale: null as string | null,
  missing: [],
  aiUsed: false,
  aiNotice: null,
})

const apps: App[] = []

const settle = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
}

async function mount(drafts = [draft('a'), draft('b'), draft('c')], openId: string | null = null) {
  const props = reactive({ drafts, openId, workflowsOn: true, nextStep: null, aiActive: true })
  const el = document.body.appendChild(document.createElement('div'))
  const app = createApp({ render: () => h(Drafts, props) })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.config.globalProperties.$page = usePage() as never
  app.mount(el)
  apps.push(app)
  await settle()

  return props
}

const button = (text: string) => [...document.querySelectorAll<HTMLButtonElement>('main button')].find((el) => el.textContent?.trim() === text)!
const filter = (text: string) => [...document.querySelectorAll<HTMLElement>('button, label')].find((el) => el.textContent?.trim() === text)!
const subject = () => document.querySelector<HTMLInputElement>('main form input:not([readonly])')?.value
const body = () => document.querySelector<HTMLTextAreaElement>('main form textarea')!
const notice = () => document.querySelector('main [role="status"]')!.textContent!.trim()

async function click(el: HTMLElement) {
  el.click()
  await settle()
}

const pick = (id: string) => click([...document.querySelectorAll('a')].find((el) => el.textContent?.includes(`Kunde ${id}`))!)

async function remove(props: { drafts: { id: string }[] }, id: string) {
  props.drafts = props.drafts.filter((entry) => entry.id !== id)
  await settle()
}

beforeEach(() => setPage({}, '/posteingang/entwuerfe'))

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  sent.length = 0
})

describe.each(['workflow', 'reminder'] as const)('Entwurf verschwindet (%s)', (source) => {
  const drafts = () => [draft('a', source), draft('b', source), draft('c', source)]

  it('keeps the page on a clicked draft that vanished', async () => {
    const props = await mount(drafts())
    await pick('b')
    expect(subject()).toBe('Betreff b')

    await remove(props, 'b')

    expect(notice()).toBe(de.drafts.gone)
    expect(document.querySelector('main form')).toBeNull()
  })

  it('keeps the page on the initially shown draft that vanished', async () => {
    const props = await mount(drafts())
    await remove(props, 'a')

    expect(notice()).toBe(de.drafts.gone)
    expect(document.querySelector('main form')).toBeNull()
  })

  it('sends no request from the vanished form', async () => {
    const props = await mount(drafts())
    const form = document.querySelector('main form')!
    const buttons = [de.inbox.send, de.inbox.discard, de.drafts.improve].map(button)

    await remove(props, 'a')
    for (const el of buttons) await click(el)
    for (const modifier of ['ctrlKey', 'metaKey']) {
      form.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', [modifier]: true, bubbles: true }))
    }

    expect(sent).toHaveLength(0)
  })

  it('carries no edit over to the next draft', async () => {
    const props = await mount(drafts())
    const input = document.querySelector<HTMLInputElement>('main form input:not([readonly])')!
    for (const el of [input, body()]) {
      el.value = 'von A'
      el.dispatchEvent(new Event('input'))
    }
    await settle()

    await remove(props, 'a')
    expect(sent).toHaveLength(0)

    await pick('b')
    expect([subject(), body().value]).toEqual(['Betreff b', 'Text b'])

    await click(button(de.inbox.send))
    const reminder = source === 'reminder'
    expect(sent.map(({ url, data }) => ({ url, data }))).toEqual([
      {
        url: reminder ? '/posteingang/entwuerfe/b/versenden' : '/posteingang/workflow-entwuerfe/b/senden',
        data: reminder ? { subject: 'Betreff b', message: 'Text b' } : { subject: 'Betreff b', body: 'Text b', reviewed: false },
      },
    ])
  })

  it('shows no late error of one draft on another', async () => {
    await mount(drafts())
    await click(button(de.inbox.send))
    await pick('b')
    sent[0].fail!({ body: 'Fehler A' })
    await settle()

    expect(document.body.textContent).not.toContain('Fehler A')
  })

  it('advances after the own send', async () => {
    const props = await mount(drafts())
    await click(button(de.inbox.send))
    await remove(props, 'a')
    sent[0].options.onSuccess!()
    await settle()

    expect(notice()).toBe('')
    expect(subject()).toBe('Betreff b')

    await remove(props, 'b')
    expect(notice()).toBe(de.drafts.gone)
  })

  it('advances after the own discard', async () => {
    const props = await mount(drafts())
    await click(button(de.inbox.discard))
    await remove(props, 'a')
    sent[0].options.onSuccess!()
    await settle()

    expect(notice()).toBe('')
    expect(subject()).toBe('Betreff b')
  })

  it('does not advance after a failed send', async () => {
    const props = await mount(drafts())
    await click(button(de.inbox.send))
    await remove(props, 'a')
    sent[0].options.onError?.()
    await settle()

    expect(notice()).toBe(de.drafts.gone)
  })

  it.each([de.inbox.send, de.inbox.discard])('shows the notice when the server finds the draft decided elsewhere (%s)', async (action) => {
    const props = await mount(drafts())
    await click(button(action))
    sent[0].fail?.({ draft: de.drafts.gone })
    await remove(props, 'a')

    expect(notice()).toBe(de.drafts.gone)
    expect(document.querySelector('main form')).toBeNull()
  })
})

describe('Entwurf-Auswahl', () => {
  it('leaves no control of a vanished stale draft', async () => {
    const props = await mount([{ ...draft('a'), stale: 'Kunde hat geantwortet' }, draft('b')])
    const labels = [de.drafts.renew, de.drafts.edit, de.drafts.improve]
    const renew = button(de.drafts.renew)

    await remove(props, 'a')
    await click(renew)

    expect(labels.map(button).filter(Boolean)).toEqual([])
    expect(sent).toHaveLength(0)
  })

  it('opens another draft on click', async () => {
    const props = await mount()
    await remove(props, 'a')
    await pick('c')

    expect(notice()).toBe('')
    expect(subject()).toBe('Betreff c')
  })

  it('shows the notice for an unknown openId', async () => {
    await mount(undefined, 'weg')

    expect(notice()).toBe(de.drafts.gone)
    expect(document.querySelector('main form')).toBeNull()
  })

  it('shows the notice when the last draft vanishes', async () => {
    const props = await mount([draft('a')])
    await remove(props, 'a')

    expect(notice()).toBe(de.drafts.gone)
    expect(document.body.textContent).not.toContain(de.drafts.emptyTitle)
  })

  it('stays on the shown draft when a newer list puts another one first', async () => {
    const props = await mount()
    props.drafts = [draft('neu'), ...props.drafts]
    await settle()

    expect(subject()).toBe('Betreff a')
  })

  it('returns to the clicked draft when the filter hides it and is cleared again', async () => {
    await mount([draft('a'), { ...draft('b'), workflow: 'Zahlungen' }])
    await pick('b')
    await click(filter('Anfrage 1'))
    expect(notice()).toBe('')
    expect(subject()).toBe('Betreff a')

    await click(filter(`${de.drafts.all} 2`))
    expect(subject()).toBe('Betreff b')
  })
})
