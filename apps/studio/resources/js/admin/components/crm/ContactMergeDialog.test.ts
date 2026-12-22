// @vitest-environment happy-dom
import { createApp, h, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import ContactMergeDialog from './ContactMergeDialog.vue'

const mocks = vi.hoisted(() => ({
  posts: [] as { url: string; data: any }[],
  pick: (() => {}) as (contact: { id: string; name: string } | null) => void,
  error: vi.fn(),
  refuse: undefined as string | undefined,
}))

vi.mock('@inertiajs/vue3', () => ({
  router: {
    post(url: string, data: unknown, options: any) {
      mocks.posts.push({ url, data })
      if (mocks.refuse) options.onError({ duplicate: mocks.refuse })
      else options.onSuccess()
    },
  },
}))
vi.mock('vue-sonner', () => ({ toast: { error: mocks.error } }))
vi.mock('@/admin/components/crm/ContactTypeahead.vue', () => ({
  default: {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    setup(_: unknown, { emit }: any) {
      mocks.pick = (contact) => emit('update:modelValue', contact)
      return () => null
    },
  },
}))

const own: Record<string, string | null> = { name: 'Anna Alt', email: 'anna@example.test', phone: null, street: null, postcode: null, city: null }
const dupe = { name: 'Anna Neu', email: 'anna@example.test', phone: '0170', street: 'Hauptstr. 1', postcode: '07743', city: 'Jena' }

const settle = () => new Promise((resolve) => setTimeout(resolve))
const respond = (body: unknown, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status }))
const click = async (label: string) => {
  ;[...document.body.querySelectorAll('button')].filter((el) => el.textContent?.trim() === label).at(-1)?.click()
  await settle()
}

const isOpen = ref(true)

async function mountDialog(sheet = own as any) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(ContactMergeDialog, { open: isOpen.value, 'onUpdate:open': (value: boolean) => (isOpen.value = value), id: 'self', sheet }) })
  app.use(createI18n({ legacy: false, locale: 'de', fallbackLocale: 'de', messages: { de } }))
  app.mount(root)
  await settle()

  return app
}

describe('ContactMergeDialog', () => {
  let app: Awaited<ReturnType<typeof mountDialog>>

  beforeEach(() => {
    mocks.posts.length = 0
    mocks.refuse = undefined
    isOpen.value = true
    mocks.error.mockClear()
  })

  afterEach(() => {
    app.unmount()
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
  })

  it('names the contact to delete before posting, then posts choices for differing fields', async () => {
    vi.stubGlobal('fetch', () => respond(dupe))
    app = await mountDialog()
    mocks.pick({ id: 'other', name: 'Anna Neu' })
    await settle()
    await click(de.contacts.merge)

    expect(document.body.textContent).toContain('Anna Neu wird gelöscht')
    expect(mocks.posts).toEqual([])

    await click(de.contacts.merge)

    expect(mocks.posts).toEqual([{
      url: '/kontakte/self/zusammenfuehren',
      data: { duplicate: 'other', choices: { name: 'survivor', phone: 'duplicate', street: 'duplicate', postcode: 'duplicate', city: 'duplicate' } },
    }])
  })

  it('takes the address from the duplicate only when the open contact has none', async () => {
    vi.stubGlobal('fetch', () => respond(dupe))
    app = await mountDialog({ ...own, street: 'Weg 2' })
    mocks.pick({ id: 'other', name: 'Anna Neu' })
    await settle()
    await click(de.contacts.merge)
    await click(de.contacts.merge)

    expect(mocks.posts[0].data.choices).toMatchObject({ street: 'survivor', postcode: 'survivor', city: 'survivor' })
  })

  it('resets the selection and toasts when the fetch is refused', async () => {
    vi.stubGlobal('fetch', () => respond({}, 403))
    app = await mountDialog()
    mocks.pick({ id: 'other', name: 'Anna Neu' })
    await settle()
    await click(de.contacts.merge)

    expect(mocks.error).toHaveBeenCalledWith(de.contacts.mergeLoadFailed)
    expect(document.body.textContent).not.toContain('wird gelöscht')
    expect(mocks.posts).toEqual([])
  })

  it('ignores a response that arrives after another contact was picked', async () => {
    const slow = ref<(value: Response) => void>()
    vi.stubGlobal('fetch', (url: string) =>
      url.endsWith('/a') ? new Promise<Response>((resolve) => (slow.value = resolve)) : respond({ ...dupe, phone: 'B-Telefon' }))
    app = await mountDialog()
    mocks.pick({ id: 'a', name: 'A' })
    await settle()
    mocks.pick({ id: 'b', name: 'B' })
    await settle()
    slow.value!(new Response(JSON.stringify({ ...dupe, phone: 'A-Telefon' })))
    await settle()

    expect(document.body.textContent).toContain('B-Telefon')
    expect(document.body.textContent).not.toContain('A-Telefon')
  })

  it('shows a server refusal on the field and keeps the dialog open', async () => {
    vi.stubGlobal('fetch', () => respond(dupe))
    mocks.refuse = 'Kontakt hat ein Portalkonto'
    app = await mountDialog()
    mocks.pick({ id: 'other', name: 'Anna Neu' })
    await settle()
    await click(de.contacts.merge)
    await click(de.contacts.merge)

    expect(document.body.textContent).toContain('Kontakt hat ein Portalkonto')
    expect(document.body.textContent).toContain(de.common.cancel)
  })

  it('clears a refusal and a missing pick when reopened', async () => {
    vi.stubGlobal('fetch', () => respond(dupe))
    mocks.refuse = 'Kontakt hat ein Portalkonto'
    app = await mountDialog()
    const reopen = async () => {
      isOpen.value = false
      await settle()
      isOpen.value = true
      await settle()
    }
    mocks.pick({ id: 'other', name: 'Anna Neu' })
    await settle()
    await click(de.contacts.merge)
    await click(de.contacts.merge)
    await reopen()

    expect(document.body.textContent).not.toContain('Kontakt hat ein Portalkonto')

    await click(de.contacts.merge)
    expect(document.body.textContent).toContain(de.common.invalid.valueMissing)
    await reopen()

    expect(document.body.textContent).not.toContain(de.common.invalid.valueMissing)
  })
})
