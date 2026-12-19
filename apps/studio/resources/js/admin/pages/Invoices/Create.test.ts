// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Create from './Create.vue'
import meta from './Create.stories'

const spy = vi.hoisted(() => ({
  live: [] as ((event: { preventDefault: () => void }) => void)[],
  form: null as { processing: boolean } | null,
}))

vi.mock('@inertiajs/vue3', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@inertiajs/vue3')>()
  const { reactive } = await import('vue')

  return {
    ...actual,
    usePage: () => ({ props: { auth: { user: { name: 'Team Nordlicht' }, can: [] }, nav: {}, brand: 'Atelier Nordlicht', recent: [], ...meta.parameters.page } }),
    router: {
      ...actual.router,
      on: (name: string, handler: (event: { preventDefault: () => void }) => void) => {
        if (name === 'live') spy.live.push(handler)
        return () => {}
      },
    },
    useForm: () => {
      const form = reactive({ processing: false, errors: {}, transform: () => form, post: () => (form.processing = true) })
      spy.form = form
      return form
    },
  }
})

describe('Rechnung aus Entwurf stellen', () => {
  it('does not reload the consumed draft while the issue request runs', async () => {
    const app = createSSRApp(Create, { ...(meta.args as object), draft: { id: 'd-1', payload: {}, contact: null } } as never)
    app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    await renderToString(app)

    const fire = () => {
      const preventDefault = vi.fn()
      spy.live.forEach((handler) => handler({ preventDefault }))
      return preventDefault
    }

    expect(spy.live).toHaveLength(1)
    expect(fire()).not.toHaveBeenCalled()

    spy.form!.processing = true
    expect(fire()).toHaveBeenCalled()
  })
})
