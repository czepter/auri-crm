// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Edit from './Edit.vue'
import meta from './Edit.stories'

type PatchOptions = {
  preserveScroll?: boolean
  onSuccess?: () => void
  onError?: (errors: Record<string, string>) => void
  onHttpException?: (response: { status: number }) => boolean | void
  onNetworkError?: () => boolean | void
}

type PatchCall = {
  url: string
  data: Record<string, unknown>
  options: PatchOptions
}

const patches = vi.hoisted(() => ({
  calls: [] as PatchCall[],
  handler: null as ((call: PatchCall) => void) | null,
}))

vi.mock('@inertiajs/vue3', async () => {
  const stub = await import('../../../../../.storybook/inertia')
  const { computed, reactive } = await import('vue')

  return {
    ...stub,
    useForm: <T extends Record<string, unknown>>(initialData: T) => {
      const initial = JSON.parse(JSON.stringify(initialData)) as T
      let transformer: ((data: T) => Record<string, unknown>) | null = null

      const form: Record<string, unknown> = reactive({
        ...initialData,
        errors: {} as Record<string, string>,
        processing: false,
        isDirty: false,
        hasErrors: computed((): boolean => Object.keys(form.errors as Record<string, string>).length > 0),
        transform: (fn: (data: T) => Record<string, unknown>) => {
          transformer = fn
          return form
        },
        reset: () => Object.assign(form, JSON.parse(JSON.stringify(initial))),
        clearErrors: () => {
          form.errors = {}
        },
        setError: (key: string, message: string) => {
          form.errors = { ...(form.errors as Record<string, string>), [key]: message }
        },
        post: () => {},
        put: () => {},
        delete: () => {},
        get: () => {},
        patch: (url: string, options: PatchOptions = {}) => {
          const raw = Object.fromEntries(Object.keys(initial).map((k) => [k, form[k]])) as T
          const data = transformer ? transformer(raw) : (raw as Record<string, unknown>)
          transformer = null
          const call: PatchCall = { url, data, options }
          patches.calls.push(call)
          patches.handler?.(call)
        },
        defaults: () => form,
      })

      return Object.assign(form, {
        data: () => Object.fromEntries(Object.keys(initial).map((k) => [k, form[k]])),
      })
    },
  }
})

vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
vi.stubGlobal('fetch', () => new Promise(() => {}))

async function settle() {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
  await nextTick()
}

async function mountPortalTab() {
  const stub = await import('../../../../../.storybook/inertia')
  stub.setPage({})

  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp(Edit, { ...meta.args! } as never)
  app.config.globalProperties.$page = stub.usePage() as never
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  await settle()

  ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === de.contacts.tab.portal)!.click()
  await settle()

  return { app, root }
}

function switchFor(root: HTMLElement, label: string): HTMLButtonElement {
  return root.querySelector<HTMLButtonElement>(`button[role="switch"][aria-label="${label}"]`)!
}

function saveStateEl(root: HTMLElement): HTMLElement {
  return root.querySelector<HTMLElement>('[data-save-state]')!
}

beforeEach(() => {
  patches.calls.length = 0
  patches.handler = null
})

afterEach(() => {
  document.body.innerHTML = ''
})

describe('Contacts/Edit portal save failure handling', () => {
  it('renders accessible switch buttons and does not coerce 0/1 greeting text to booleans', async () => {
    const { app, root } = await mountPortalTab()
    const quotesSwitch = switchFor(root, de.contacts.portalKey.accept_quotes)

    expect(quotesSwitch.tagName).toBe('BUTTON')
    expect(quotesSwitch.getAttribute('type')).toBe('button')
    expect(quotesSwitch.getAttribute('aria-checked')).toBe('true')

    const welcomeInput = root.querySelector<HTMLTextAreaElement>('#portal-welcome-inquiry')!
    welcomeInput.value = '1'
    welcomeInput.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()
    welcomeInput.dispatchEvent(new Event('blur', { bubbles: true }))
    await settle()

    expect(patches.calls).toHaveLength(1)
    expect(patches.calls[0].data.welcome_inquiry).toBe('1')
    expect(typeof patches.calls[0].data.welcome_inquiry).toBe('string')

    app.unmount()
  })

  it('reverts toggle, preserves greeting text, shows alert + retry on network error, and saves only on success', async () => {
    let networkResult: boolean | void = undefined
    patches.handler = (call) => {
      networkResult = call.options.onNetworkError?.()
    }

    const { app, root } = await mountPortalTab()
    const welcomeInput = root.querySelector<HTMLTextAreaElement>('#portal-welcome-inquiry')!
    welcomeInput.value = 'Willkommen Lena'
    welcomeInput.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()

    const quotesSwitch = switchFor(root, de.contacts.portalKey.accept_quotes)
    expect(quotesSwitch.getAttribute('aria-checked')).toBe('true')

    quotesSwitch.click()
    await settle()

    expect(networkResult).toBe(false)
    expect(patches.calls).toHaveLength(1)
    expect(patches.calls[0].data.accept_quotes).toBe(false)
    expect(patches.calls[0].data.welcome_inquiry).toBe('Willkommen Lena')

    // Toggle reverted to confirmed server state; typed greeting preserved.
    expect(quotesSwitch.getAttribute('aria-checked')).toBe('true')
    expect(welcomeInput.value).toBe('Willkommen Lena')

    // Alert banner visible, SaveState shows error (not saved, not bare dirty).
    const alert = root.querySelector('[role="alert"]')!
    expect(alert.textContent).toContain(de.contacts.portalSaveOffline)
    expect(alert.textContent).toContain(de.contacts.portalSaveRetry)
    expect(saveStateEl(root).dataset.state).toBe('error')
    expect(saveStateEl(root).textContent).not.toContain(de.common.saved)
    expect(saveStateEl(root).textContent).not.toContain(de.common.saveDirty)

    // Clicking the toggle again sends the intended new value (false), not true.
    patches.handler = (call) => {
      call.options.onNetworkError?.()
    }
    quotesSwitch.click()
    await settle()

    expect(patches.calls).toHaveLength(2)
    expect(patches.calls[1].data.accept_quotes).toBe(false)
    expect(quotesSwitch.getAttribute('aria-checked')).toBe('true')

    // Clicking "Erneut versuchen" retries the intended value and succeeds.
    patches.handler = (call) => {
      call.options.onSuccess?.()
    }
    const retryButton = [...root.querySelectorAll<HTMLButtonElement>('[role="alert"] button')].find(
      (btn) => btn.textContent?.trim() === de.contacts.portalSaveRetry,
    )!
    retryButton.click()
    await settle()

    expect(patches.calls).toHaveLength(3)
    expect(patches.calls[2].data.accept_quotes).toBe(false)
    expect(patches.calls[2].data.welcome_inquiry).toBe('Willkommen Lena')
    expect(quotesSwitch.getAttribute('aria-checked')).toBe('false')
    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect(saveStateEl(root).dataset.state).toBe('saved')
    expect(saveStateEl(root).textContent).toContain(de.common.saved)

    app.unmount()
  })

  it('reverts toggle, preserves greeting text, and shows server error alert on HTTP 500', async () => {
    let httpResult: boolean | void = undefined
    patches.handler = (call) => {
      httpResult = call.options.onHttpException?.({ status: 500 })
    }

    const { app, root } = await mountPortalTab()
    const welcomeInput = root.querySelector<HTMLTextAreaElement>('#portal-welcome-active')!
    welcomeInput.value = 'Schön, dass ihr da seid'
    welcomeInput.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()

    const downloadsSwitch = switchFor(root, de.contacts.portalKey.gallery_downloads)
    expect(downloadsSwitch.getAttribute('aria-checked')).toBe('true')

    downloadsSwitch.click()
    await settle()

    expect(httpResult).toBe(false)
    expect(downloadsSwitch.getAttribute('aria-checked')).toBe('true')
    expect(welcomeInput.value).toBe('Schön, dass ihr da seid')

    const alert = root.querySelector('[role="alert"]')!
    expect(alert.textContent).toContain(de.contacts.portalSaveFailed)
    expect(saveStateEl(root).dataset.state).toBe('error')

    app.unmount()
  })

  it('shows validation message and reverts switch on 422 error', async () => {
    patches.handler = (call) => {
      call.options.onError?.({ welcome_inquiry: 'Begrüßung zu lang.' })
    }

    const { app, root } = await mountPortalTab()
    const welcomeInput = root.querySelector<HTMLTextAreaElement>('#portal-welcome-inquiry')!
    welcomeInput.value = 'Sehr langer Text'
    welcomeInput.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()

    const quotesSwitch = switchFor(root, de.contacts.portalKey.accept_quotes)
    quotesSwitch.click()
    await settle()

    expect(quotesSwitch.getAttribute('aria-checked')).toBe('true')
    expect(welcomeInput.value).toBe('Sehr langer Text')
    expect(root.querySelector('[role="alert"]')?.textContent).toContain('Begrüßung zu lang.')
    expect(saveStateEl(root).dataset.state).toBe('error')

    app.unmount()
  })
})
