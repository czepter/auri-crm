// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import InquiryReplyWorkspace from './InquiryReplyWorkspace.vue'

type PostCall = {
  url: string
  data: Record<string, unknown>
  options: Record<string, (...args: unknown[]) => void>
}

const postCalls: PostCall[] = []
const routerReload = vi.fn()
let nextPostBehavior:
  | { type: 'success' }
  | { type: 'pending' }
  | { type: 'error'; errors: Record<string, string> } = { type: 'success' }

vi.mock('@inertiajs/vue3', async () => {
  const { reactive, defineComponent } = await import('vue')
  return {
    Link: defineComponent({
      props: { href: { type: String, required: true } },
      template: '<a :href="href"><slot /></a>',
    }),
    router: {
      reload: (...args: unknown[]) => routerReload(...args),
    },
    useForm: (initial: Record<string, unknown>) => {
      let transformFn: (data: Record<string, unknown>) => Record<string, unknown> = (d) => d
      const form = reactive({
        ...initial,
        processing: false,
        errors: {} as Record<string, string>,
        hasErrors: false,
        transform(fn: (data: Record<string, unknown>) => Record<string, unknown>) {
          transformFn = fn
          return form
        },
        clearErrors(...fields: string[]) {
          if (!fields.length) {
            form.errors = {}
            form.hasErrors = false
            return
          }
          for (const field of fields) delete form.errors[field]
          form.hasErrors = Object.keys(form.errors).length > 0
        },
        setError(field: string, message: string) {
          form.errors = { ...form.errors, [field]: message }
          form.hasErrors = true
        },
        post(url: string, options: Record<string, (...args: unknown[]) => void> = {}) {
          const payload: Record<string, unknown> = {}
          for (const key of Object.keys(initial)) payload[key] = (form as Record<string, unknown>)[key]
          const transformed = transformFn(payload)
          transformFn = (d) => d
          postCalls.push({ url, data: transformed, options })
          form.processing = true
          if (nextPostBehavior.type === 'pending') {
            return
          }
          if (nextPostBehavior.type === 'error') {
            form.errors = { ...nextPostBehavior.errors }
            form.hasErrors = true
            form.processing = false
            options.onError?.(form.errors)
            options.onFinish?.()
            return
          }
          form.errors = {}
          form.hasErrors = false
          form.processing = false
          options.onSuccess?.()
          options.onFinish?.()
        },
      })
      return form
    },
  }
})

const templates: App.Documents.Data.MailTemplateData[] = [
  {
    id: 'tpl-other',
    name: 'Angebot verschickt',
    subject: 'Dein Angebot',
    body: 'Anbei das Angebot.',
    unknownFields: [],
  },
  {
    id: 'tpl-booked',
    name: 'Termin vergeben',
    subject: 'Euer Wunschtermin am 12.06.2027',
    body: 'Hallo Charlotte, am 12.06.2027 sind wir leider schon vergeben.',
    unknownFields: [],
  },
  {
    id: 'tpl-available',
    name: 'Zusage mit Kennenlernen',
    subject: 'Euer Termin am 12.06.2027 ist noch frei',
    body: 'Hallo Charlotte, der 12.06.2027 ist bei uns noch frei.',
    unknownFields: [],
  },
  {
    id: 'tpl-pricing',
    name: 'Preisrahmen',
    subject: 'Preisrahmen für Hochzeit Charlotte & Paul',
    body: 'Hallo Charlotte, gern gebe ich dir eine Orientierung zum Preisrahmen.',
    unknownFields: [],
  },
]

const baseProps = () => ({
  lead: {
    id: 'case-1',
    projectId: 'case-1',
    name: 'Hochzeit Charlotte & Paul',
    typeLabel: 'Hochzeit',
    sourceLabel: 'Empfehlung',
    inquiryText: 'Hallo ihr zwei, wir heiraten am 12.06.2027 auf Gut Basthorst.',
    outcomeLabel: null as string | null,
    waitingDays: 10,
  },
  primaryDate: '2027-06-12' as string | null,
  primaryVenue: 'Gut Basthorst' as string | null,
  primaryContact: {
    id: 'c-1',
    name: 'Charlotte Vehse',
    email: 'charlotte@example.com' as string | null,
    phone: '+49 170 123456' as string | null,
  },
  conflicts: [] as App.Crm.Data.DateConflictData[],
  week: [] as { date: string; what: string; projectId: string }[],
  mailTemplates: templates,
  replyToken: 'tok-abc-123',
  partialReply: null as { token: string; subject: string; body: string } | null,
  replyBlocker: null as string | null,
  latestMessageId: null as string | null,
  canManageMessages: true,
  canManageQuotes: true,
  canManageShoots: true,
})

let app: ReturnType<typeof createApp> | undefined

function mountWorkspace(overrides: Partial<ReturnType<typeof baseProps>> = {}) {
  const root = document.createElement('div')
  document.body.appendChild(root)
  app = createApp(InquiryReplyWorkspace, { ...baseProps(), ...overrides } as never)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  return root
}

const findButton = (root: HTMLElement, text: string) =>
  [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === text)

beforeEach(() => {
  postCalls.length = 0
  routerReload.mockReset()
  nextPostBehavior = { type: 'success' }
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true })
})

afterEach(() => {
  app?.unmount()
  document.body.innerHTML = ''
})

describe('InquiryReplyWorkspace', () => {
  it('shows booked conflict unmistakably, competing inquiry note when free, and open date state', async () => {
    const bookedRoot = mountWorkspace({
      conflicts: [
        {
          source: 'shoot',
          projectId: 'p-existing',
          projectName: 'Hochzeit Meyer',
          venue: 'Schloss Ahrensburg',
          kind: 'Hochzeit',
          label: null,
          personId: null,
          booked: true,
        },
      ],
    })
    await nextTick()
    expect(bookedRoot.textContent).toContain('12.06.2027 ist bereits belegt')
    expect(bookedRoot.textContent).toContain('Hochzeit Meyer')
    expect(bookedRoot.querySelector('[data-slot="date-check"]')?.getAttribute('data-state')).toBe('booked')

    app?.unmount()
    document.body.innerHTML = ''

    const inquiryRoot = mountWorkspace({
      conflicts: [
        {
          source: 'shoot',
          projectId: 'p-lorenz',
          projectName: 'Familie Lorenz',
          venue: null,
          kind: 'Hochzeit',
          label: null,
          personId: null,
          booked: false,
        },
      ],
    })
    await nextTick()
    expect(inquiryRoot.textContent).toContain('12.06.2027 ist noch frei')
    expect(inquiryRoot.textContent).toContain('Familie Lorenz')
    expect(inquiryRoot.querySelector('[data-slot="date-check"]')?.getAttribute('data-state')).toBe('inquiry')

    app?.unmount()
    document.body.innerHTML = ''

    const openDateRoot = mountWorkspace({ primaryDate: null, conflicts: [] })
    await nextTick()
    expect(openDateRoot.textContent).toContain('Termin noch offen')
  })

  it('orders the 3 inquiry templates first, switches subject and body, and avoids middots', async () => {
    const root = mountWorkspace()
    await nextTick()

    const templateButtons = [...root.querySelectorAll<HTMLButtonElement>('[data-slot="template-picker"] button')]
    expect(templateButtons.map((b) => b.textContent?.trim())).toEqual([
      'Zusage mit Kennenlernen',
      'Preisrahmen',
      'Termin vergeben',
    ])
    expect(templateButtons[0].getAttribute('aria-pressed')).toBe('true')

    const subjectInput = root.querySelector<HTMLInputElement>('input[name="subject"]')!
    const bodyInput = root.querySelector<HTMLTextAreaElement>('textarea[name="body"]')!
    expect(subjectInput.value).toBe('Euer Termin am 12.06.2027 ist noch frei')
    expect(bodyInput.value).toContain('12.06.2027 ist bei uns noch frei')
    expect(root.textContent).not.toContain('·')

    templateButtons[1].click()
    await nextTick()
    expect(templateButtons[1].getAttribute('aria-pressed')).toBe('true')
    expect(subjectInput.value).toBe('Preisrahmen für Hochzeit Charlotte & Paul')
    expect(bodyInput.value).toContain('Preisrahmen')
  })

  it('shows "Senden und absagen" and explicit close notice ONLY for decline mail (Ida UX decision)', async () => {
    const root = mountWorkspace()
    await nextTick()

    // Non-decline default: no decline button, no close warning
    expect(findButton(root, 'Senden und absagen')).toBeUndefined()
    expect(findButton(root, 'Antwort senden')).toBeDefined()
    expect(findButton(root, 'Senden und Angebot anlegen')).toBeDefined()
    expect(root.querySelector('[data-slot="decline-notice"]')).toBeNull()

    // Switch to "Termin vergeben" -> visible notice + dedicated button + non-closing fallback
    findButton(root, 'Termin vergeben')!.click()
    await nextTick()
    expect(root.querySelector('[data-slot="decline-notice"]')?.textContent).toContain('geschlossen')
    expect(findButton(root, 'Senden und absagen')).toBeDefined()
    expect(findButton(root, 'Nur senden')).toBeDefined()
    expect(findButton(root, 'Senden und Angebot anlegen')).toBeUndefined()

    // Clicking "Nur senden" does NOT pass then=decline (never closes silently)
    findButton(root, 'Nur senden')!.click()
    await nextTick()
    expect(postCalls).toHaveLength(1)
    expect(postCalls[0].data.then).toBeUndefined()

    // Clicking "Senden und absagen" explicitly sends then=decline
    findButton(root, 'Senden und absagen')!.click()
    await nextTick()
    expect(postCalls).toHaveLength(2)
    expect(postCalls[1].url).toBe('/anfragen/case-1/antworten')
    expect(postCalls[1].data.then).toBe('decline')

    // Switching back to non-decline hides "Senden und absagen" and notice
    findButton(root, 'Zusage mit Kennenlernen')!.click()
    await nextTick()
    expect(findButton(root, 'Senden und absagen')).toBeUndefined()
    expect(root.querySelector('[data-slot="decline-notice"]')).toBeNull()
  })

  it('sends create_quote when "Senden und Angebot anlegen" is clicked and hides it without quote permission', async () => {
    const root = mountWorkspace()
    await nextTick()

    findButton(root, 'Senden und Angebot anlegen')!.click()
    await nextTick()
    expect(postCalls).toHaveLength(1)
    expect(postCalls[0].data).toMatchObject({
      send_token: 'tok-abc-123',
      expected_latest_message_id: null,
      then: 'create_quote',
    })

    app?.unmount()
    document.body.innerHTML = ''

    const noQuoteRoot = mountWorkspace({ canManageQuotes: false })
    await nextTick()
    expect(findButton(noQuoteRoot, 'Senden und Angebot anlegen')).toBeUndefined()
  })

  it('prevents double-click duplicate submission while request is in flight', async () => {
    nextPostBehavior = { type: 'pending' }
    const root = mountWorkspace()
    await nextTick()

    const sendBtn = findButton(root, 'Antwort senden')!
    sendBtn.click()
    await nextTick()
    sendBtn.click()
    findButton(root, 'Senden und Angebot anlegen')!.click()
    await nextTick()

    expect(postCalls).toHaveLength(1)
    expect(sendBtn.disabled).toBe(true)
    expect(root.querySelector('[role="status"]')?.textContent).toContain('Wird gesendet')
  })

  it('preserves edited subject and body when delivery fails and allows retry with same send_token', async () => {
    nextPostBehavior = {
      type: 'error',
      errors: { mail: 'Die Antwort konnte nicht gesendet werden. Bitte versuche es erneut.' },
    }
    const root = mountWorkspace()
    await nextTick()

    const subjectInput = root.querySelector<HTMLInputElement>('input[name="subject"]')!
    const bodyInput = root.querySelector<HTMLTextAreaElement>('textarea[name="body"]')!
    subjectInput.value = 'Mein eigener Betreff'
    subjectInput.dispatchEvent(new Event('input'))
    bodyInput.value = 'Mein wichtiger eigener Antworttext.'
    bodyInput.dispatchEvent(new Event('input'))
    await nextTick()

    findButton(root, 'Antwort senden')!.click()
    await nextTick()

    expect(root.querySelector('[role="alert"]')?.textContent).toContain('nicht gesendet')
    expect(subjectInput.value).toBe('Mein eigener Betreff')
    expect(bodyInput.value).toBe('Mein wichtiger eigener Antworttext.')

    nextPostBehavior = { type: 'success' }
    findButton(root, 'Noch einmal senden')!.click()
    await nextTick()

    expect(postCalls).toHaveLength(2)
    expect(postCalls[1].data).toMatchObject({
      subject: 'Mein eigener Betreff',
      body: 'Mein wichtiger eigener Antworttext.',
      send_token: 'tok-abc-123',
    })
  })

  it('handles stale second tab error by keeping draft text and offering reload', async () => {
    nextPostBehavior = {
      type: 'error',
      errors: { reply: 'In der Zwischenzeit gab es eine neue Nachricht. Bitte prüfe den Verlauf.' },
    }
    const root = mountWorkspace({ latestMessageId: 'msg-42' })
    await nextTick()

    const bodyInput = root.querySelector<HTMLTextAreaElement>('textarea[name="body"]')!
    bodyInput.value = 'Entwurf aus Tab 2.'
    bodyInput.dispatchEvent(new Event('input'))
    await nextTick()

    findButton(root, 'Antwort senden')!.click()
    await nextTick()

    expect(postCalls[0].data.expected_latest_message_id).toBe('msg-42')
    expect(root.querySelector('[role="alert"]')?.textContent).toContain('neue Nachricht')
    expect(bodyInput.value).toBe('Entwurf aus Tab 2.')

    const reloadBtn = findButton(root, 'Stand neu laden')!
    expect(reloadBtn).toBeDefined()
    reloadBtn.click()
    expect(routerReload).toHaveBeenCalledOnce()
  })

  it('D-2: hides Stand neu laden and shows partial-delivery warning when replyPartialPending is true', async () => {
    nextPostBehavior = {
      type: 'error',
      errors: {
        reply: 'Ein Teil der Empfänger hat diese Antwort bereits erhalten. Betreff und Text unverändert erneut senden.',
      },
    }
    const root = mountWorkspace({ replyPartialPending: true } as never)
    await nextTick()

    findButton(root, 'Antwort senden')!.click()
    await nextTick()

    expect(root.querySelector('[role="alert"]')?.textContent).toContain('Teilweise gesendet')
    expect(root.querySelector('[role="alert"]')?.textContent).not.toContain('Stand veraltet')
    expect(findButton(root, 'Stand neu laden')).toBeUndefined()
  })

  it('Fund 2: hides Stand neu laden in dashboard drawer when error bag carries reply_partial without replyPartialPending prop', async () => {
    nextPostBehavior = {
      type: 'error',
      errors: {
        reply: 'Ein Teil der Empfänger hat diese Antwort bereits erhalten. Betreff und Text unverändert erneut senden.',
        reply_partial: '1',
      },
    }
    const root = mountWorkspace()
    await nextTick()

    findButton(root, 'Antwort senden')!.click()
    await nextTick()

    expect(root.querySelector('[role="alert"]')?.textContent).toContain('Teilweise gesendet')
    expect(root.querySelector('[role="alert"]')?.textContent).not.toContain('Stand veraltet')
    expect(findButton(root, 'Stand neu laden')).toBeUndefined()
  })

  it('Nachfix: sends partialReply.token only when subject and body are unchanged, otherwise uses fresh replyToken', async () => {
    const root = mountWorkspace({
      replyToken: 'fresh-tok-2',
      partialReply: {
        token: 'partial-tok-1',
        subject: 'Mein zuletzt abgeschickter Betreff',
        body: 'Mein zuletzt abgeschickter Text.',
      },
    } as never)
    await nextTick()

    // F-03: On reload / reopen with an open partial delivery, the last sent text is prefilled.
    const subjectInput = root.querySelector<HTMLInputElement>('input[name="subject"]')!
    const bodyInput = root.querySelector<HTMLTextAreaElement>('textarea[name="body"]')!
    expect(subjectInput.value).toBe('Mein zuletzt abgeschickter Betreff')
    expect(bodyInput.value).toBe('Mein zuletzt abgeschickter Text.')

    // Unchanged text matching the open partial delivery reuses partialReply.token
    findButton(root, 'Antwort senden')!.click()
    await nextTick()
    expect(postCalls).toHaveLength(1)
    expect(postCalls[0].data.send_token).toBe('partial-tok-1')

    // Deliberately changed body after reload uses fresh replyToken (new message stays possible)
    bodyInput.value = 'Komplett neue Nachricht.'
    bodyInput.dispatchEvent(new Event('input'))
    await nextTick()

    findButton(root, 'Antwort senden')!.click()
    await nextTick()
    expect(postCalls).toHaveLength(2)
    expect(postCalls[1].data.send_token).toBe('fresh-tok-2')
  })

  it('blocks sending on replyBlocker, missing permission, offline, or unresolved placeholders', async () => {
    const blockedRoot = mountWorkspace({ replyBlocker: 'Charlotte hat keine E-Mail-Adresse.' })
    await nextTick()
    expect(blockedRoot.textContent).toContain('Charlotte hat keine E-Mail-Adresse.')
    expect(findButton(blockedRoot, 'Antwort senden')!.disabled).toBe(true)

    app?.unmount()
    document.body.innerHTML = ''

    const noPermRoot = mountWorkspace({ canManageMessages: false })
    await nextTick()
    expect(findButton(noPermRoot, 'Antwort senden')).toBeUndefined()
    expect(noPermRoot.textContent).toContain('keine Nachrichten')

    app?.unmount()
    document.body.innerHTML = ''

    const offlineRoot = mountWorkspace()
    await nextTick()
    Object.defineProperty(navigator, 'onLine', { value: false, configurable: true })
    window.dispatchEvent(new Event('offline'))
    await nextTick()
    expect(offlineRoot.textContent).toContain('Keine Verbindung')
    expect(findButton(offlineRoot, 'Antwort senden')!.disabled).toBe(true)
    // Textarea remains editable while offline
    const ta = offlineRoot.querySelector<HTMLTextAreaElement>('textarea[name="body"]')!
    expect(ta.disabled).toBe(false)

    Object.defineProperty(navigator, 'onLine', { value: true, configurable: true })
    window.dispatchEvent(new Event('online'))
    await nextTick()
    expect(findButton(offlineRoot, 'Antwort senden')!.disabled).toBe(false)

    // Unresolved merge field guard
    ta.value = 'Hallo {{ contact.name }}'
    ta.dispatchEvent(new Event('input'))
    await nextTick()
    findButton(offlineRoot, 'Antwort senden')!.click()
    await nextTick()
    expect(postCalls).toHaveLength(0)
    expect(offlineRoot.textContent).toContain('nicht aufgelöstes Feld')
    expect(ta.value).toBe('Hallo {{ contact.name }}')
  })

  it('T-F1: shows open partial-delivery notice on mount and offers a restore action when text is edited away', async () => {
    const root = mountWorkspace({
      replyToken: 'tok-fresh-ui',
      partialReply: {
        token: 'tok-open-partial',
        subject: 'Mein individueller Betreff',
        body: 'Mein individueller Text an c1.',
      },
    })
    await nextTick()

    expect(root.textContent).toContain('Teilweise gesendet')

    const bodyInput = root.querySelector<HTMLTextAreaElement>('textarea[name="body"]')!
    expect(bodyInput.value).toBe('Mein individueller Text an c1.')

    bodyInput.value = 'Versehentlich geänderter Text'
    bodyInput.dispatchEvent(new Event('input'))
    await nextTick()

    const restoreBtn = findButton(root, 'Originaltext wiederherstellen')
    expect(restoreBtn).toBeDefined()
    restoreBtn!.click()
    await nextTick()

    expect(bodyInput.value).toBe('Mein individueller Text an c1.')
  })

  it('T-F2: uses container-query layout instead of viewport max-[1024px] so the 639px dashboard drawer stacks cleanly at 1280px', async () => {
    const root = mountWorkspace()
    await nextTick()

    const container = root.firstElementChild as HTMLElement
    expect(container.className).toContain('@container')
    expect(root.innerHTML).not.toContain('max-[1024px]:grid-cols-1')
  })
})
