// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import { router } from '@inertiajs/vue3'
import de from '@/locales/de.json'
import Questionnaire from './Questionnaire.vue'

vi.mock('@/portal/components/PortalShell.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('@/portal/components/PortalHeader.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/portal/components/PortalFooter.vue', () => ({ default: { template: '<div />' } }))

type Field = App.Crm.Data.FormInstanceFieldData

const textField = (id: string, label: string, currentAnswer: string | null = null): Field => ({
  id, label, type: 'short_text', typeLabel: 'Kurztext', required: false, help: null, options: null,
  currentAnswer, answeredAt: currentAnswer ? '2026-12-27T10:00:00+00:00' : null,
  groupPhotos: null, fileFormats: null, fileMaxSize: null, fileMultiple: false, files: [],
})

const fileField = (id: string, label: string): Field => ({
  id, label, type: 'file', typeLabel: 'Datei', required: false, help: null, options: null,
  currentAnswer: null, answeredAt: null, groupPhotos: null, fileFormats: ['pdf'], fileMaxSize: 5, fileMultiple: false, files: [],
})

const flush = async () => {
  for (let i = 0; i < 5; i++) {
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()
  }
}

function mount(fields: Field[], revision = 'rev-1') {
  const state = reactive({
    contact: { name: 'Anna' },
    baseUrl: '/fragebogen/tok-1',
    project: { id: 'p1', name: 'Hochzeit' },
    questionnaire: { id: 'f1', name: 'Vor der Hochzeit', closed: false, revision, fields },
  })

  const host = document.body.appendChild(document.createElement('div'))
  const app = createApp(defineComponent({ render: () => h(Questionnaire as never, state as never) }))
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(host)

  return { state, host }
}

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('Questionnaire.vue conflict and question-change protection', () => {
  it('sends revision on submit and shows a visible alert while keeping typed answers when questions changed', async () => {
    const { host } = mount([textField('q1', 'Erster Tanz')], 'rev-initial')
    const sent: any[] = []
    const message = 'Die Fragen wurden inzwischen geändert. Bitte neu laden.'

    vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
      sent.push({ url: _url, options })
      void Promise.resolve(options.onError?.({ revision: message })).then(() => options.onFinish?.({}))
    }) as never)

    const input = host.querySelector<HTMLInputElement>('input[type="text"]')!
    input.value = 'Walzer'
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new FocusEvent('focusout', { bubbles: true }))
    await flush()

    host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()

    expect(sent).toHaveLength(1)
    expect(sent[0].options.data.revision).toBe('rev-initial')
    expect(host.querySelector('[role="alert"]')?.textContent).toContain(message)
    expect(host.querySelector<HTMLInputElement>('input[type="text"]')!.value).toBe('Walzer')
  })

  it('sends revision with preserveState on file upload and shows upload conflict error without wiping typed text', async () => {
    const { host } = mount([textField('q1', 'Erster Tanz'), fileField('f1', 'Ablaufplan')], 'rev-initial')
    const postSpy = vi.spyOn(router, 'post').mockImplementation(((_url: string, _data: any, options: any) => {
      void Promise.resolve(options?.onError?.({ revision: 'Die Fragen wurden inzwischen geändert. Bitte neu laden.' }))
    }) as never)

    const input = host.querySelector<HTMLInputElement>('input[type="text"]')!
    input.value = 'Mein Text'
    input.dispatchEvent(new Event('input'))
    await flush()

    const fileInput = host.querySelector<HTMLInputElement>('input[type="file"]')!
    const file = new File(['%PDF'], 'plan.pdf', { type: 'application/pdf' })
    Object.defineProperty(fileInput, 'files', { value: [file] })
    fileInput.dispatchEvent(new Event('change'))
    await flush()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect((postSpy.mock.calls[0][1] as Record<string, unknown>).revision).toBe('rev-initial')
    expect((postSpy.mock.calls[0][2] as Record<string, unknown>).preserveState).toBe(true)
    expect(host.querySelector('[role="alert"]')?.textContent).toContain('Die Fragen wurden inzwischen geändert')
    expect(host.querySelector<HTMLInputElement>('input[type="text"]')!.value).toBe('Mein Text')
  })

  it('warns the second tab with alert and in-flow per-field error, jumps to the conflicting step, and keeps typed text', async () => {
    const fields = [
      textField('q1', 'Frage 1'),
      textField('q2', 'Frage 2'),
      textField('q3', 'Frage 3'),
      textField('q4', 'Frage 4'),
      textField('q5', 'Frage 5'),
    ]
    const { host } = mount(fields, 'rev-1')
    const conflict = 'Diese Frage wurde inzwischen anderswo beantwortet. Bitte neu laden.'

    // Edit Q1 on step 1, blur it (adds to touched), then advance to step 2.
    const q1Input = host.querySelector<HTMLInputElement>('input[type="text"]')!
    q1Input.value = 'Tab 2 Antwort'
    q1Input.dispatchEvent(new Event('input'))
    q1Input.dispatchEvent(new FocusEvent('focusout', { bubbles: true }))
    await flush()

    host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()

    // On step 2, submit and receive a conflict error on Q1 from step 1.
    vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
      void Promise.resolve(options.onError?.({
        'answers.q1': conflict,
        revision: conflict,
      })).then(() => options.onFinish?.({}))
    }) as never)

    host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()

    const alert = host.querySelector('[role="alert"]')
    const fieldStatus = host.querySelector('[role="status"]')

    expect(alert?.textContent).toContain(conflict)
    expect(fieldStatus?.textContent).toContain(conflict)
    expect(fieldStatus?.className).not.toContain('absolute')
    expect(host.querySelector<HTMLInputElement>('input[type="text"]')!.value).toBe('Tab 2 Antwort')
  })

  it('keeps initial answerRevision for text submit after a file upload succeeds', async () => {
    const { state, host } = mount([textField('q1', 'Erster Tanz'), fileField('f1', 'Ablaufplan')], 'rev-initial')
    const sent: any[] = []

    vi.spyOn(router, 'post').mockImplementation(((_url: string, _data: any, options: any) => {
      state.questionnaire.revision = 'rev-after-upload'
      void Promise.resolve(options?.onSuccess?.({ props: {} }))
    }) as never)

    vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
      sent.push(options.data)
      void Promise.resolve(options.onFinish?.({}))
    }) as never)

    const input = host.querySelector<HTMLInputElement>('input[type="text"]')!
    input.value = 'Tango'
    input.dispatchEvent(new Event('input'))
    await flush()

    const fileInput = host.querySelector<HTMLInputElement>('input[type="file"]')!
    Object.defineProperty(fileInput, 'files', { value: [new File(['%PDF'], 'plan.pdf', { type: 'application/pdf' })] })
    fileInput.dispatchEvent(new Event('change'))
    await flush()

    host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()

    expect(sent).toHaveLength(1)
    expect(sent[0].revision).toBe('rev-initial')
  })

  it('handles HTTP and network errors on submit, upload and removeFile while preserving typed answers', async () => {
    const fileWithItem: Field = {
      ...fileField('f1', 'Ablaufplan'),
      files: [{ id: 'file-1', name: 'plan.pdf', size: 1024, uploadedAt: '2026-12-27T10:00:00+00:00' }],
    }
    const { host } = mount([textField('q1', 'Erster Tanz'), fileWithItem], 'rev-initial')

    const input = host.querySelector<HTMLInputElement>('input[type="text"]')!
    input.value = 'Walzer'
    input.dispatchEvent(new Event('input'))
    await flush()

    // Submit hits 403 (closed in the meantime) -> returns false and shows alert.
    let submitResult: unknown
    vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
      submitResult = options.onHttpException?.({ status: 403 })
      void Promise.resolve(options.onFinish?.({}))
    }) as never)
    host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()

    expect(submitResult).toBe(false)
    expect(host.querySelector('[role="alert"]')?.textContent).toContain(de.common.uploadForbidden)
    expect(host.querySelector<HTMLInputElement>('input[type="text"]')!.value).toBe('Walzer')

    // Upload hits 413 -> returns false and shows field + form alert.
    let uploadResult: unknown
    vi.spyOn(router, 'post').mockImplementation(((_url: string, _data: any, options: any) => {
      uploadResult = options?.onHttpException?.({ status: 413 })
    }) as never)
    const fileInput = host.querySelector<HTMLInputElement>('input[type="file"]')!
    Object.defineProperty(fileInput, 'files', { value: [new File(['%PDF'], 'big.pdf', { type: 'application/pdf' })] })
    fileInput.dispatchEvent(new Event('change'))
    await flush()

    expect(uploadResult).toBe(false)
    expect(host.querySelector('[role="alert"]')?.textContent).toContain(de.common.uploadTooLarge)
    expect(host.querySelector<HTMLInputElement>('input[type="text"]')!.value).toBe('Walzer')

    // removeFile sends revision and handles network error cleanly.
    let deleteResult: unknown
    const deleteSpy = vi.spyOn(router, 'delete').mockImplementation(((_url: string, options: any) => {
      deleteResult = options?.onNetworkError?.()
    }) as never)
    const removeBtn = [...host.querySelectorAll('button')].find((b) => b.textContent?.trim() === de.common.remove)!
    removeBtn.click()
    await flush()

    expect(deleteSpy).toHaveBeenCalledTimes(1)
    expect((deleteSpy.mock.calls[0][1] as Record<string, any>).data?.revision).toBe('rev-initial')
    expect(deleteResult).toBe(false)
    expect(host.querySelector('[role="alert"]')?.textContent).toContain(de.common.deleteFailed)
    expect(host.querySelector<HTMLInputElement>('input[type="text"]')!.value).toBe('Walzer')
  })

  it('clamps step within bounds if pages shrink after a prop update', async () => {
    const { state, host } = mount([
      textField('q1', 'Frage 1'),
      textField('q2', 'Frage 2'),
      textField('q3', 'Frage 3'),
      textField('q4', 'Frage 4'),
      textField('q5', 'Frage 5'),
    ], 'rev-1')

    // Advance to step 2 (index 1).
    host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()
    expect(host.textContent).toContain('2 / 2')

    // Studio removes fields so only 1 page remains.
    state.questionnaire.fields = [textField('q1', 'Frage 1')]
    await flush()

    // Submitting must not throw TypeError from out-of-bounds step.
    const visitSpy = vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: any) => {
      void Promise.resolve(options.onFinish?.({}))
    }) as never)
    expect(() => {
      host.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    }).not.toThrow()
    await flush()
    expect(visitSpy).toHaveBeenCalledTimes(1)
  })
})
