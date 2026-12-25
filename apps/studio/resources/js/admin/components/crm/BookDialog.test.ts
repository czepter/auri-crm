// @vitest-environment happy-dom
import { createApp, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import BookDialog from './BookDialog.vue'

const mocks = vi.hoisted(() => ({ post: vi.fn(), remove: vi.fn(), toast: Object.assign(vi.fn(), { error: vi.fn() }) }))

vi.mock('@inertiajs/vue3', () => ({ router: { post: mocks.post, delete: mocks.remove } }))
vi.mock('vue-sonner', () => ({ toast: mocks.toast }))

const settle = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
}
const button = (label: string) => [...document.querySelectorAll('button')].find((el) => el.textContent?.trim() === label)!

const one = { id: 'q1', number: 'AN-1', gross: 119000 }
const open = ref(false)
let app: ReturnType<typeof createApp>
let opener: HTMLButtonElement

async function mount(quotes = [one]) {
  opener = document.createElement('button')
  const root = document.createElement('div')
  document.body.append(opener, root)
  app = createApp({ render: () => h(BookDialog, { open: open.value, 'onUpdate:open': (value: boolean) => (open.value = value), quotes, url: '/auftraege/p/buchung', opener: () => opener }) })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  open.value = true
  await settle()
}

describe('BookDialog', () => {
  beforeEach(() => {
    open.value = false
    vi.clearAllMocks()
  })

  afterEach(() => {
    app.unmount()
    document.body.innerHTML = ''
  })

  it('opens on the safe answer, and Escape cancels back to the opener', async () => {
    await mount()

    expect(document.activeElement).toBe(button(de.bookDialog.bookOnly))

    document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await settle()

    expect(open.value).toBe(false)
    expect(document.querySelector('[role=alertdialog]')).toBeNull()
    expect(document.activeElement).toBe(opener)
    expect(mocks.post).not.toHaveBeenCalled()
  })

  it('books without the quote, naming it as open', async () => {
    await mount()
    button(de.bookDialog.bookOnly).click()
    const [url, data, options] = mocks.post.mock.calls[0]
    await settle()

    expect([url, data]).toEqual(['/auftraege/p/buchung', {}])
    expect(button(de.bookDialog.bookAndAccept).disabled).toBe(true)

    options.onSuccess()
    expect(mocks.toast).toHaveBeenCalledWith('Projekt gebucht. Angebot AN-1 bleibt offen.')
  })

  it('accepts on yes and offers ten seconds to take it back', async () => {
    await mount()
    button(de.bookDialog.bookAndAccept).click()
    const [, data, options] = mocks.post.mock.calls[0]
    options.onSuccess()
    const [message, toast] = mocks.toast.mock.calls[0]

    expect(data).toEqual({ quote: 'q1' })
    expect(message).toBe('Projekt gebucht. Angebot AN-1 als angenommen markiert.')
    expect(toast.duration).toBe(10_000)

    toast.action.onClick()
    expect(mocks.remove.mock.calls[0][0]).toBe('/angebote/q1/angenommen')
    mocks.remove.mock.calls[0][1].onError({ quote: 'Annahme bleibt' })
    expect(mocks.toast.error).toHaveBeenCalledWith('Annahme bleibt')
    mocks.remove.mock.calls[0][1].onSuccess()
    expect(mocks.toast).toHaveBeenCalledWith('Annahme zurückgenommen. Angebot AN-1 ist wieder offen.')
  })

  it('preselects none of several quotes', async () => {
    await mount([one, { id: 'q2', number: 'AN-2', gross: 100 }])

    expect(document.body.textContent).toContain(de.bookDialog.none)
    expect(button(de.bookDialog.bookAndAccept).disabled).toBe(true)

    button(de.bookDialog.bookOnly).click()
    mocks.post.mock.calls[0][2].onSuccess()
    expect(mocks.toast).toHaveBeenCalledWith('Projekt gebucht. Angebote AN-1, AN-2 bleiben offen.')
  })
})
