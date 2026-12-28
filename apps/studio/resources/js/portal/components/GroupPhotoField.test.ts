// @vitest-environment happy-dom
import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import GroupPhotoField from './GroupPhotoField.vue'

const flush = async () => {
  for (let i = 0; i < 4; i++) {
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()
  }
}

afterEach(() => {
  document.body.innerHTML = ''
})

describe('GroupPhotoField empty emission', () => {
  it('emits an empty string when the last shot is removed and no people remain', async () => {
    const model = ref('')
    const host = document.body.appendChild(document.createElement('div'))
    const app = createApp(defineComponent({
      render: () => h(GroupPhotoField as never, {
        modelValue: model.value,
        'onUpdate:modelValue': (v: string) => { model.value = v },
        suggestions: ['Familie'],
        minutesPerGroup: 2,
      }),
    }))
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    app.mount(host)

    const addBtn = [...host.querySelectorAll('button')].find((b) => b.textContent?.includes('Familie'))!
    addBtn.click()
    await flush()
    expect(model.value).toContain('Familie')

    const removeBtn = [...host.querySelectorAll('button')].find((b) => b.textContent?.trim() === '×')!
    removeBtn.click()
    await flush()

    expect(model.value).toBe('')
  })
})
