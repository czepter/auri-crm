// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import { studioSettings } from '../../__stories__/fixtures'
import { settings as portalSettings } from '../Portal.stories'
import BusinessDataGate from './BusinessDataGate.vue'

const sent = vi.hoisted(() => [] as { url: string; data: Record<string, unknown> }[])

// A recording stand-in: every request succeeds at once and calls onSuccess.
vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')

  return {
    router: { visit: () => {} },
    useForm(data: Record<string, unknown>) {
      let transform = (values: Record<string, unknown>) => values
      const form: any = reactive({
        ...data,
        errors: {} as Record<string, string>,
        processing: false,
        transform(fn: typeof transform) {
          transform = fn
          return form
        },
        clearErrors(...fields: string[]) {
          for (const field of fields) delete form.errors[field]
        },
        setError(field: string, message: string) {
          form.errors[field] = message
        },
      })
      const request = (url: string, options: { onSuccess?: () => void }) => {
        const { errors, processing, ...values } = form
        sent.push({ url, data: transform(JSON.parse(JSON.stringify(values))) })
        options.onSuccess?.()
      }
      form.patch = request
      form.post = request

      return form
    },
  }
})

const filled = { ...studioSettings, vatMode: 'standard' as const }

function mountGate(settings = filled, done = vi.fn()) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({
    render: () => h(BusinessDataGate, {
      open: true,
      settings,
      portalSettings: { ...portalSettings, widerrufUrl: 'https://atelier-nordlicht.de/widerruf' },
      legalTemplates: [],
      missing: ['widerruf'],
      onDone: done,
    }),
  })
  app.use(createI18n({ legacy: false, locale: 'de', fallbackLocale: 'de', messages: { de } }))
  app.mount(root)

  return { done, app }
}

const settle = () => new Promise((resolve) => setTimeout(resolve))

async function save() {
  await settle()
  const button = [...document.body.querySelectorAll('button')].find((el) => el.textContent?.trim() === de.gates.saveAndContinue)
  button?.click()
  await settle()
}

describe('BusinessDataGate', () => {
  beforeEach(() => {
    sent.length = 0
  })

  afterEach(() => {
    document.body.replaceChildren()
  })

  it('stays open and sends nothing while Firma is empty', async () => {
    const { done, app } = mountGate({ ...filled, legalName: '' })

    await save()

    expect(sent).toEqual([])
    expect(done).not.toHaveBeenCalled()
    expect(document.body.textContent).toContain(de.common.invalid.valueMissing)
    app.unmount()
  })

  it('saves profile, Umsatzsteuer and Widerruf in turn, then closes', async () => {
    const { done, app } = mountGate()

    await save()

    expect(sent.map((request) => request.url)).toEqual(['/einstellungen', '/einstellungen/ust', '/einstellungen/impressum-agb'])
    expect(sent[2].data).toMatchObject({ portal_legal_widerruf_url: 'https://atelier-nordlicht.de/widerruf', portal_legal_widerruf_family: null })
    expect(done).toHaveBeenCalledOnce()
    app.unmount()
  })
})
