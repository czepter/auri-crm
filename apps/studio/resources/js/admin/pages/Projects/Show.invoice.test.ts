// @vitest-environment happy-dom
import { createApp, h, nextTick, type App } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { setPage, usePage } from '../../../../../.storybook/inertia'
import de from '@/locales/de.json'
import { pageCommands } from '@/admin/lib/paletteCommands'
import CaseRail from '@/admin/components/crm/CaseRail.vue'
import Show from './Show.vue'
import meta from './Show.stories'

const post = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  return {
    ...inertia,
    router: { ...inertia.router, post },
    useForm: (data: Record<string, unknown>) => Object.assign(inertia.useForm(data), { post }),
  }
})

vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
vi.stubGlobal('fetch', () => new Promise(() => {}))
Object.defineProperty(document, 'fonts', { value: { ready: new Promise(() => {}) } })

beforeEach(() => setPage({}))

const apps: App[] = []

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount())
  document.body.innerHTML = ''
  post.mockClear()
})

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve))
}

const due = new Date(Date.now() - 3 * 86_400_000).toISOString().slice(0, 10)
const rate = { id: 'i-9', label: 'Anzahlung', amount: 141_000, dueOn: due, payableOn: due, status: 'scheduled', statusLabel: 'Offen', invoiceId: null, invoiceNumber: null, isLate: true, paidAmount: 0, remaining: 141_000 }
const header = {
  ...meta.args!.header!,
  isBooked: true,
  canManagePaymentPlan: true,
  paymentPlan: { id: 'pp-1', total: 141_000, openTotal: 141_000, reference: null, settledOn: null, installments: [rate] },
}

function mount(component: object, props: object) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(component, props as never) })
  app.config.globalProperties.$page = usePage() as never
  apps.push(app)
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
  return root
}

const triggers = (root: HTMLElement) => [...root.querySelectorAll('button')].filter((el) => el.textContent?.trim() === de.payments.issueInvoice)
const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')
const confirm = () => [...dialog()!.querySelectorAll('button')].find((el) => el.textContent?.trim() === de.payments.issueInvoice)!

async function expectConfirmation() {
  await settle()
  expect(post).not.toHaveBeenCalled()
  expect(dialog()!.textContent).toContain('Jana Rahn')
  expect(dialog()!.textContent).toContain('1.410,00')

  confirm().click()
  await settle()

  expect(post).toHaveBeenCalledTimes(1)
  expect(post.mock.calls[0][0]).toBe('/raten/i-9/rechnung')
}

it('asks before the head button issues the due rate', async () => {
  const root = mount(Show, { ...meta.args, quote: null, header })

  triggers(root)[0].click()

  await expectConfirmation()
})

it('asks before a payment row issues its rate', async () => {
  const root = mount(Show, { ...meta.args, quote: null, header })

  triggers(root).at(-1)!.click()

  await expectConfirmation()
})

it('asks before the palette command issues the due rate', async () => {
  mount(Show, { ...meta.args, quote: null, header })
  await settle()

  pageCommands.value.find((command) => command.id === 'rate')!.run!()

  await expectConfirmation()
})

it('asks before the rail issues a rate', async () => {
  const root = mount(CaseRail, { header })

  triggers(root)[0].click()

  await expectConfirmation()
})
