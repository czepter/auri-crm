// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { router } from '../../../../../.storybook/inertia'
import { header, leadHeader } from '../../pages/__stories__/fixtures'
import { pageCommands } from '@/admin/lib/paletteCommands'
import ProjectShell from './ProjectShell.vue'

const formPost = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data)
      return Object.assign(form, {
        post: (url: string) => {
          formPost(url)
          form.processing = true
        },
      })
    },
  }
})
// happy-dom has no FontFaceSet; the shell waits on it to centre the active tab.
Object.defineProperty(document, 'fonts', { value: { ready: Promise.resolve() } })

const apps: App[] = []

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  formPost.mockClear()
  vi.restoreAllMocks()
})

const settle = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
}

const byText = (selector: string, text: string) =>
  [...document.querySelectorAll<HTMLElement>(selector)].find((el) => el.textContent?.trim() === text)!

it('deletes the inquiry on a plain click, without reloading the deleted page for its own live update', async () => {
  const destroy = vi.spyOn(router, 'delete')
  const off = vi.fn()
  const on = vi.spyOn(router, 'on').mockReturnValue(off)
  const root = document.createElement('div')
  document.body.append(root)
  createApp({ render: () => h(ProjectShell, { header: leadHeader, active: 'overview' }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await settle()

  const trigger = document.querySelector<HTMLElement>(`button[aria-label="${de.project.more}"]`)!
  trigger.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Enter' }))
  await settle()
  byText('[role=menuitem]', de.project.deleteMenu).click()
  await settle()

  byText('[role=alertdialog] button', de.common.delete).click()
  await settle()

  expect(destroy).toHaveBeenCalledWith(`/auftraege/${leadHeader.id}`, expect.objectContaining({ onFinish: off }))

  // The Storybook router's `on` takes no arguments, so its mock calls are typed empty.
  const calls = on.mock.calls as unknown as [string, (event: Event) => void][]
  const [, handler] = calls.find(([name]) => name === 'live')!
  const live = new Event('inertia:live', { cancelable: true })
  handler(live)
  expect(live.defaultPrevented).toBe(true)
})

const rate = { id: 'i-9', label: 'Anzahlung', amount: 141_000, dueOn: '2026-09-01', payableOn: '2026-09-01', status: 'scheduled' as const, statusLabel: 'Offen', invoiceId: null, invoiceNumber: null, isLate: true, paidAmount: 0, remaining: 141_000 } as App.Payments.Data.PaymentInstallmentData
const rateHeader: App.Crm.Screens.CaseHeaderData = {
  ...header,
  paymentPlan: { id: 'pp-1', total: 141_000, openTotal: 141_000, reference: null, settledOn: null, installments: [rate], hints: [], offers: [], takesNewRates: true },
  nextAction: { label: 'project.depositIssueStep', href: null, post: '/raten/i-9/rechnung' },
}
const completeHeader: App.Crm.Screens.CaseHeaderData = {
  ...rateHeader,
  nextAction: { label: 'project.completeMenu', href: null, post: `/auftraege/${header.id}/abschluss` },
}

async function mountShell(shellHeader: App.Crm.Screens.CaseHeaderData) {
  const post = vi.spyOn(router, 'post')
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(ProjectShell, { header: shellHeader, active: 'overview' }) })
  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  await settle()

  return post
}

const headButton = () => byText('button', de.project.depositIssueStep)
const dialog = () => document.querySelector<HTMLElement>('[role=dialog]')
const inDialog = (text: string) => byText('[role=dialog] button', text) as HTMLButtonElement
const runNext = () => pageCommands.value.find((command) => command.id === 'next')!.run!()

it('asks before the head button issues the next rate, and posts it once', async () => {
  const post = await mountShell(rateHeader)

  headButton().click()
  await settle()
  expect(dialog()).not.toBeNull()
  expect(post).not.toHaveBeenCalled()
  expect(formPost).not.toHaveBeenCalled()

  const confirm = inDialog(de.payments.issueInvoice)
  confirm.click()
  confirm.click()
  await settle()

  expect(formPost).toHaveBeenCalledTimes(1)
  expect(formPost).toHaveBeenCalledWith('/raten/i-9/rechnung')
  expect(post).not.toHaveBeenCalled()
})

it('asks before the palette command issues the next rate, and posts it once', async () => {
  const post = await mountShell(rateHeader)

  runNext()
  await settle()

  expect(dialog()!.textContent).toContain('Jana Rahn')
  expect(post).not.toHaveBeenCalled()
  expect(formPost).not.toHaveBeenCalled()

  const confirm = inDialog(de.payments.issueInvoice)
  confirm.click()
  confirm.click()
  await settle()

  expect(formPost).toHaveBeenCalledTimes(1)
  expect(formPost).toHaveBeenCalledWith('/raten/i-9/rechnung')
  expect(post).not.toHaveBeenCalled()
})

it.each([
  ['cancel', () => inDialog(de.common.cancel).click()],
  ['the close button', () => inDialog(de.common.close).click()],
  ['Escape', () => dialog()!.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Escape' }))],
])('closes the rate dialog by %s without posting', async (_name, dismiss) => {
  const post = await mountShell(rateHeader)
  headButton().click()
  await settle()

  dismiss()
  await settle()

  expect(dialog()).toBeNull()
  expect(post).not.toHaveBeenCalled()
  expect(formPost).not.toHaveBeenCalled()
})

it('blocks the next rate while the project has no primary contact', async () => {
  await mountShell({ ...rateHeader, people: [] })

  headButton().click()
  await settle()

  expect(dialog()!.textContent).toContain(de.payments.issueNoRecipient)
  expect(byText('[role=dialog] a', de.payments.issuePickPrimary)).toBeDefined()
  expect(inDialog(de.payments.issueInvoice).disabled).toBe(true)
})

it('posts a next step that is no rate at once, from the head and the palette', async () => {
  const post = await mountShell(completeHeader)

  byText('button', de.project.completeMenu).click()
  runNext()
  await settle()

  expect(dialog()).toBeNull()
  expect(post).toHaveBeenCalledTimes(2)
  expect(post.mock.calls.map((call) => call[0 as never])).toEqual([completeHeader.nextAction!.post, completeHeader.nextAction!.post])
})
