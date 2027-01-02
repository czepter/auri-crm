import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta from './Show.stories'

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/vue3')>()

    return {
        ...actual,
        usePage: () => ({
            props: {
                auth: { user: { name: 'Team Nordlicht' }, can: [] },
                nav: {},
                brand: 'Atelier Nordlicht',
                recent: [],
            },
        }),
    }
})

vi.stubGlobal('window', { location: new URL('http://localhost/') })

async function render(args: unknown = meta.args, over: object = {}) {
    const app = createSSRApp(Show, { ...(args as object), ...over } as never)
    app.config.globalProperties.$page = { props: { brand: 'Atelier Nordlicht' } } as typeof app.config.globalProperties.$page
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))

    return renderToString(app)
}

describe('Projektübersicht', () => {
    it('names the quote without rates once the settled plan has none left', async () => {
        const header = meta.args!.header!
        const plan = { total: 0, openTotal: 0, settledOn: '2026-08-01', installments: [], offers: [], hints: [{ quoteId: 'q-b', number: 'AN-2', amount: 53_500, timeByHand: false }] }
        const html = await render(meta.args, { header: { ...header, canManagePaymentPlan: true, paymentPlan: plan } })

        expect(html).toContain('Für Angebot AN-2 über 535,00\u00a0€ gibt es keine Raten, der Zahlungsplan ist schon abgeschlossen. Stell dafür eine neue Rechnung')
        expect(html).toContain('Nicht nötig')
        expect(html).not.toContain('Raten anlegen')
        expect(html).not.toMatch(/aria-label="\d+ %"/)
    })

    it('draws bar and rates of a running and of a paid plan', async () => {
        const header = meta.args!.header!
        const rate = { id: 'i1', label: 'Anzahlung', amount: 100, dueOn: '2026-10-01', payableOn: '2026-10-01', status: 'scheduled', invoiceId: null, invoiceNumber: null }

        for (const [openTotal, paidTotal, paidShare, share] of [[100, 0, 0, '0 %'], [0, 100, 100, '100 %']] as const) {
            const plan = { total: 100, openTotal, paidTotal, paidShare, settledOn: null, installments: [rate], offers: [], hints: [] }
            const html = await render(meta.args, { header: { ...header, paymentPlan: plan } })

            expect(html).toContain(`aria-label="${share}"`)
            expect(html).toContain('>Anzahlung</b>')
        }
    })

    it('leaves the payment section away without rates and hints', async () => {
        const header = meta.args!.header!
        const cancelled = { id: 'i1', label: 'Anzahlung', amount: 100, dueOn: '2026-10-01', status: 'cancelled' }
        const plan = { total: 0, openTotal: 0, settledOn: '2026-08-01', installments: [cancelled], offers: [], hints: [] }
        const html = await render(meta.args, { header: { ...header, paymentPlan: plan, canCreatePaymentPlan: false } })

        expect(html).not.toContain('>Zahlungen</h')
    })
})
