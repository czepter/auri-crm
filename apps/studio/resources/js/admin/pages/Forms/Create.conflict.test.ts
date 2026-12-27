// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import Create from './Create.vue'

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/ui/page/FormShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/admin/components/crm/ProjectTypeahead.vue', () => ({ default: { template: '<input />' } }))

const MESSAGE = 'Inzwischen geändert. Bitte erneut öffnen.'

const field = (id: string, label: string) => ({
  id, label, type: 'short_text', typeLabel: 'Kurztext', required: false, help: null, options: null,
  currentAnswer: null, answeredAt: null, groupPhotos: null, fileFormats: null, fileMaxSize: null, fileMultiple: false, files: [],
})

const instance = (revision: string, name: string, fields = [field('a', 'Wer kommt?')]) => ({
  id: 'f1', name, revision, sharedAt: null, closedAt: null, shareUrl: null, sourceTemplateName: null, fields,
})

const flush = async () => {
  for (let i = 0; i < 5; i++) {
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()
  }
}

/** The server refuses a stale revision, and either way the redirect brings its current copy. */
function mount() {
  const state = reactive({
    project: { id: 'p1', name: 'Hochzeit', contactName: 'Anna' },
    formTemplates: [],
    fieldTypes: [{ value: 'short_text', label: 'Kurztext' }],
    instance: instance('r1', 'Ablauf'),
  })
  const sent: { name: string; revision: string; fields: { id: string | null }[] }[] = []

  vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
    const data = JSON.parse(JSON.stringify(options.data))
    sent.push(data)
    const conflict = data.revision !== state.instance.revision

    if (!conflict) {
      state.instance = instance(`${data.revision}+`, data.name, data.fields.map((row: any, i: number) => field(row.id ?? `server-${i}`, row.label)))
    }

    const done = conflict ? options.onError?.({ revision: MESSAGE }) : options.onSuccess?.({ props: { instance: state.instance, errors: {} } })
    void Promise.resolve(done).then(() => options.onFinish?.({}))
  }) as never)

  const host = document.body.appendChild(document.createElement('div'))
  const app = createApp(defineComponent({ render: () => h(Create as never, state as never) }))
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.config.globalProperties.$page = { props: {} } as never
  app.mount(host)

  const name = () => host.querySelector<HTMLInputElement>('input[maxlength="255"]')!
  const rename = async (value: string) => {
    name().value = value
    name().dispatchEvent(new Event('input'))
    await flush()
  }
  const save = async () => {
    host.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()
  }

  return { state, sent, host, name, rename, save }
}

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('Fragen speichern im Assistenten', () => {
  it('shows the conflict and keeps what was typed', async () => {
    const { state, sent, host, name, rename, save } = mount()

    await rename('Meine Fassung')
    state.instance = instance('r9', 'Fassung von anderswo')
    await save()

    expect(host.textContent).toContain(MESSAGE)
    expect(name().value).toBe('Meine Fassung')

    await save()

    expect(sent.map((data) => data.revision)).toEqual(['r1', 'r1'])
  })

  it('follows the saved copy, so the next save sends the new ids', async () => {
    const { sent, host, save } = mount()

    ;[...host.querySelectorAll<HTMLElement>('button, a')].find((el) => el.textContent?.trim() === 'Kurztext')!.click()
    await flush()
    const label = host.querySelector<HTMLInputElement>('#field-label-1')!
    label.value = 'Wo wird gefeiert?'
    label.dispatchEvent(new Event('input'))
    await save()
    await save()

    expect(sent[1].fields.map((row) => row.id)).toEqual(['a', 'server-1'])
    expect(sent[1].revision).toBe('r1+')
  })
})
