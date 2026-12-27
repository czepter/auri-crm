// @vitest-environment happy-dom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import FormFieldsEditor, { type FormFieldRow } from './FormFieldsEditor.vue'

const flush = async () => {
  for (let i = 0; i < 5; i++) {
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()
  }
}

function mount(initial: FormFieldRow[]) {
  const fields = ref<FormFieldRow[]>(initial)
  const host = document.body.appendChild(document.createElement('div'))
  const app = createApp(defineComponent({
    render: () => h(FormFieldsEditor as never, {
      modelValue: fields.value,
      'onUpdate:modelValue': (next: FormFieldRow[]) => { fields.value = next },
      fieldTypes: [
        { value: 'short_text', label: 'Kurztext' },
        { value: 'file', label: 'Datei' },
      ],
    }),
  }))
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(host)

  const click = async (text: string, root: ParentNode = document.body) => {
    const target = [...root.querySelectorAll<HTMLElement>('button, a')].find((el) => el.textContent?.trim() === text)
    if (!target) throw new Error(`no control "${text}"`)
    target.click()
    await flush()
  }

  return { fields, host, click }
}

afterEach(() => {
  document.body.innerHTML = ''
})

describe('FormFieldsEditor answered-question removal confirmation', () => {
  it('asks for confirmation mentioning answer and file before removing an answered question', async () => {
    const { fields, click } = mount([
      {
        id: 'f1',
        answered: true,
        label: 'Ablaufplan',
        type: 'file',
        required: false,
        optionsText: 'pdf',
        fileMaxSize: 5,
        fileMultiple: false,
        helpText: '',
      },
    ])

    await click(de.formTemplates.edit)
    await click(de.common.remove)

    // Field must STILL exist until confirmed.
    expect(fields.value).toHaveLength(1)

    const dialog = document.body.querySelector('[role="alertdialog"]')
    expect(dialog).not.toBeNull()
    expect(dialog!.textContent).toContain('Ablaufplan')
    expect(dialog!.textContent).toContain('Antwort')
    expect(dialog!.textContent).toContain('Datei')

    // Cancelling keeps the question intact.
    await click(de.common.cancel, dialog!)
    expect(fields.value).toHaveLength(1)
    expect(document.body.querySelector('[role="alertdialog"]')).toBeNull()

    // Confirming removes the question.
    await click(de.common.remove)
    const dialogAgain = document.body.querySelector('[role="alertdialog"]')!
    await click(de.common.remove, dialogAgain)
    expect(fields.value).toHaveLength(0)
  })

  it('removes an unanswered question immediately without confirmation', async () => {
    const { fields, click } = mount([
      {
        id: 'f2',
        answered: false,
        label: 'Unbeantwortet',
        type: 'short_text',
        required: false,
        optionsText: '',
        helpText: '',
      },
    ])

    await click(de.formTemplates.edit)
    await click(de.common.remove)

    expect(document.body.querySelector('[role="alertdialog"]')).toBeNull()
    expect(fields.value).toHaveLength(0)
  })
})
