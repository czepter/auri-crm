// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import Forms from './Forms.vue'

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/admin/components/crm/ProjectShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))

type Row = { id: string | null; label: string; type: string; required: boolean }

const field = (id: string, label: string) => ({
  id, label, type: 'short_text', typeLabel: 'Kurztext', required: false, help: null, options: null,
  currentAnswer: null as string | null, answeredAt: null as string | null, groupPhotos: null, fileFormats: null, fileMaxSize: null, fileMultiple: false, files: [],
})

const flush = async () => {
  for (let i = 0; i < 5; i++) {
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()
  }
}

function mount() {
  const state = reactive({
    header: { id: 'p1', isBooked: true, canManageForms: true },
    formTemplates: [],
    fieldTypes: [{ value: 'short_text', label: 'Kurztext' }],
    formInstances: [{
      id: 'f1', name: 'Ablauf', revision: 'r1', sharedAt: null, closedAt: null, shareUrl: null,
      fields: [field('a', 'Wer kommt?')],
    }],
  })
  const sent: { name: string; revision: string; fields: Row[] }[] = []

  // Stands in for the server: a row without an id becomes a new field, and the redirect refreshes the props.
  vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
    const data = JSON.parse(JSON.stringify(options.data))
    sent.push(data)
    const instance = state.formInstances[0]
    instance.fields = data.fields.map((row: Row, i: number) => field(row.id ?? `server-${sent.length}-${i}`, row.label))
    instance.revision = `r${sent.length + 1}`
    void Promise.resolve(options.onSuccess?.({ props: {} })).then(() => options.onFinish?.({}))
  }) as never)

  const host = document.body.appendChild(document.createElement('div'))
  const app = createApp(defineComponent({ render: () => h(Forms as never, state as never) }))
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(host)

  const click = async (text: string) => {
    const target = [...host.querySelectorAll<HTMLElement>('button, a')].find((el) => el.textContent?.trim() === text)
    if (!target) throw new Error(`no control "${text}"`)
    target.click()
    await flush()
  }

  return { state, sent, host, click }
}

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('Fragen erneut speichern', () => {
  it('sends the id of a field added by the previous save', async () => {
    const { state, sent, host, click } = mount()

    await click(de.formInstances.editQuestions)
    await click('Kurztext')
    const label = host.querySelector<HTMLInputElement>('#field-label-1')!
    label.value = 'Wo wird gefeiert?'
    label.dispatchEvent(new Event('input'))
    await click(de.common.save)

    const added = state.formInstances[0].fields[1].id

    await click(de.formInstances.editQuestions)
    await click(de.common.save)

    expect(sent).toHaveLength(2)
    expect(sent[1].fields.map((row) => row.id)).toEqual(['a', added])
  })

  it('opens on what was saved elsewhere in the meantime, with its revision', async () => {
    const { state, sent, click } = mount()

    await click(de.formInstances.editQuestions)
    await click(de.common.cancel)

    state.formInstances[0].fields = [field('a', 'Wer kommt alles?'), field('b', 'Neu von anderswo')]
    state.formInstances[0].revision = 'r9'

    await click(de.formInstances.editQuestions)
    await click(de.common.save)

    expect(sent[0].fields.map((row) => [row.id, row.label])).toEqual([['a', 'Wer kommt alles?'], ['b', 'Neu von anderswo']])
    expect(sent[0].revision).toBe('r9')
  })

  it('shows a refused save and keeps what was typed', async () => {
    const { host, click } = mount()
    const message = 'Inzwischen geändert. Bitte erneut öffnen.'

    await click(de.formInstances.editQuestions)
    const name = host.querySelector<HTMLInputElement>('input[maxlength="255"]')!
    name.value = 'Meine Fassung'
    name.dispatchEvent(new Event('input'))
    vi.mocked(router.visit).mockImplementation(((_url: string, options: any) => {
      void Promise.resolve(options.onError?.({ revision: message })).then(() => options.onFinish?.({}))
    }) as never)
    await click(de.common.save)

    const alert = host.querySelector('[role="alert"]')!
    expect(alert?.textContent).toContain(message)
    expect(alert.compareDocumentPosition(name) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(host.querySelector<HTMLInputElement>('input[maxlength="255"]')!.value).toBe('Meine Fassung')
  })

  it('sends revision when saving answers and shows both alert and field error on conflict', async () => {
    const { host, click } = mount()
    const conflict = 'Diese Frage wurde inzwischen anderswo beantwortet. Bitte neu laden.'
    const sent: any[] = []

    await click(de.formInstances.edit)
    const textarea = host.querySelector<HTMLTextAreaElement>('textarea')!
    textarea.value = 'Tab 2'
    textarea.dispatchEvent(new Event('input'))
    await flush()

    vi.mocked(router.visit).mockImplementation(((_url: string, options: any) => {
      sent.push(options.data)
      void Promise.resolve(options.onError?.({ 'answers.a': conflict, revision: conflict })).then(() => options.onFinish?.({}))
    }) as never)

    await click(de.common.save)

    expect(sent).toHaveLength(1)
    expect(sent[0].revision).toBe('r1')
    expect(host.querySelector('[role="alert"]')?.textContent).toContain(conflict)
    expect(host.querySelector('[role="status"]')?.textContent).toContain(conflict)
    expect(host.querySelector<HTMLTextAreaElement>('textarea')!.value).toBe('Tab 2')
  })

  it('confirms before removing an answered question in Forms.vue and names answer and file loss', async () => {
    const { state, host, click } = mount()
    state.formInstances[0].fields[0].currentAnswer = 'Oma'
    state.formInstances[0].fields[0].answeredAt = '2026-12-27T10:00:00+00:00'

    await click(de.formInstances.editQuestions)
    await click(de.formTemplates.edit)
    await click(de.common.remove)

    const dialog = document.body.querySelector('[role="alertdialog"]')
    expect(dialog).not.toBeNull()
    expect(dialog!.textContent).toContain('Antwort')
    expect(dialog!.textContent).toContain('Datei')

    // Field is still present in the form until confirmed.
    expect(host.querySelector<HTMLInputElement>('#field-label-0')?.value).toBe('Wer kommt?')
  })

  it('maps HTTP and network errors on upload/remove in Forms.vue and shows file/revision errors at the field', async () => {
    const { state, host, click } = mount()
    state.formInstances[0].fields.push({
      id: 'f-file',
      label: 'Ablaufplan',
      type: 'file',
      typeLabel: 'Datei',
      required: false,
      help: null,
      options: null,
      currentAnswer: null,
      answeredAt: '2026-12-27T10:00:00+00:00',
      groupPhotos: null,
      fileFormats: ['pdf'],
      fileMaxSize: 5,
      fileMultiple: false,
      files: [{ id: 'file-1', name: 'plan.pdf', size: 1000, uploadedAt: '2026-12-27T10:00:00+00:00' }],
    } as never)

    await click(de.formInstances.edit)

    const upload = async (handler: (options: any) => void) => {
      vi.spyOn(router, 'post').mockImplementationOnce(((_url: string, _data: any, options: any) => {
        handler(options)
      }) as never)
      const fileInput = host.querySelector<HTMLInputElement>('input[type="file"]')!
      Object.defineProperty(fileInput, 'files', { value: [new File(['%PDF'], 'neu.pdf', { type: 'application/pdf' })], configurable: true })
      fileInput.dispatchEvent(new Event('change'))
      await flush()
    }

    // 422 under `file` key must appear at the field itself ([role="status"]), not only at the card top.
    await upload((options) => options.onError?.({ file: 'Ungültiger Dateityp' }))
    expect(host.querySelector('[role="status"]')?.textContent).toContain('Ungültiger Dateityp')

    // 413 must map to uploadTooLarge, not uploadMissing.
    let res413: unknown
    await upload((options) => { res413 = options.onHttpException?.({ status: 413 }) })
    expect(res413).toBe(false)
    expect(host.querySelector('[role="status"]')?.textContent).toContain(de.common.uploadTooLarge)

    // Network error must map to uploadFailed and return false.
    let resNet: unknown
    await upload((options) => { resNet = options.onNetworkError?.() })
    expect(resNet).toBe(false)
    expect(host.querySelector('[role="status"]')?.textContent).toContain(de.common.uploadFailed)

    // removeFile HTTP 404 must be caught cleanly and shown at the field.
    let resDel: unknown
    vi.spyOn(router, 'delete').mockImplementationOnce(((_url: string, options: any) => {
      resDel = options?.onHttpException?.({ status: 404 })
    }) as never)
    await click(de.common.remove)
    expect(resDel).toBe(false)
    expect(host.querySelector('[role="status"]')?.textContent).toContain(de.common.uploadMissing)
  })
})
