// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, createSSRApp, h, nextTick } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import { header } from '../../pages/__stories__/fixtures'
import ProjectUpcoming from './ProjectUpcoming.vue'

const formPost = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
    const inertia = await import('../../../../../.storybook/inertia')
    return {
        ...inertia,
        useForm: (data: Record<string, unknown>) => Object.assign(inertia.useForm(data), { post: formPost }),
    }
})

afterEach(() => {
    document.body.innerHTML = ''
    formPost.mockClear()
})

const item = (kind: string, over: Partial<App.Crm.Data.UpcomingData> = {}) => ({
    key: kind, kind, title: 'RE-2026-1', date: '2027-01-09', overdue: false, days: 0, amount: null, href: '/x', installment: null, ...over,
})

async function render(items: App.Crm.Data.UpcomingData[]) {
    const app = createSSRApp(ProjectUpcoming, { items })
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

    return (await renderToString(app)).replace(/\u00a0/g, ' ')
}

describe('ProjectUpcoming', () => {
    it('writes out what is overdue and folds everything past three', async () => {
        const html = await render([
            item('invoiceOverdue', { overdue: true, days: 4, amount: 119000 }),
            item('shoot', { title: 'Trauung' }),
            item('quoteExpiring', { title: 'AN-2026-5' }),
            item('task', { title: 'Vierte' }),
        ])

        expect(html).toContain('RE-2026-1 ist seit 4 Tagen überfällig · 1.190 €')
        expect(html).toContain('Trauung am Sa., 09.01.2027')
        expect(html).toContain('AN-2026-5 läuft am 09.01. ab')
        expect(html).not.toContain('Vierte')
        expect(html).toContain('1 weitere anzeigen')
    })

    it('says so when nothing is open', async () => {
        expect(await render([])).toContain('Gerade ist nichts offen.')
    })
})

const rate = { id: 'i-9', label: 'Anzahlung', amount: 141_000 } as App.Payments.Data.PaymentInstallmentData
const rateHeader: App.Crm.Screens.CaseHeaderData = {
    ...header,
    paymentPlan: { id: 'pp-1', total: 141_000, openTotal: 141_000, reference: null, settledOn: null, installments: [rate], hints: [], offers: [], takesNewRates: true },
}
const missing = (installment: string | null) => item('invoiceMissing', { title: null, date: '2027-03-01', amount: 141_000, href: null, installment })

const settle = async () => {
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve))
}

const issueButton = (scope: ParentNode) => [...scope.querySelectorAll('button')].find((el) => el.textContent?.trim() === de.payments.issueInvoice)

function mount(items: App.Crm.Data.UpcomingData[]) {
    const root = document.createElement('div')
    document.body.append(root)
    createApp({ render: () => h(ProjectUpcoming, { items, header: rateHeader }) })
        .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
        .mount(root)

    return root
}

describe('ProjectUpcoming with a missing invoice', () => {
    it('names the missing invoice with its date and amount', async () => {
        expect(await render([missing('i-9')])).toContain('Rechnung fehlt · fällig am 01.03. · 1.410 €')
    })

    it('opens the dialog and posts only on confirm', async () => {
        const root = mount([missing('i-9')])

        issueButton(root)!.click()
        await settle()

        const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
        expect(formPost).not.toHaveBeenCalled()

        issueButton(dialog)!.click()

        expect(formPost).toHaveBeenCalledTimes(1)
        expect(formPost.mock.calls[0][0]).toBe('/raten/i-9/rechnung')
    })

    it('offers no button to who may not issue', () => {
        const root = mount([missing(null)])

        expect(root.textContent).toContain('Rechnung fehlt')
        expect(root.querySelector('button, a')).toBeNull()
    })

    it('says nothing is open only without any item', async () => {
        expect(await render([missing(null)])).not.toContain(de.project.upcoming.empty)
        expect(await render([])).toContain(de.project.upcoming.empty)
    })
})
