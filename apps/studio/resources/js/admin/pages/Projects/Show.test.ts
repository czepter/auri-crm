import { describe, expect, it, vi } from 'vitest'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createI18n } from 'vue-i18n'
import de from '@/locales/de.json'
import Show from './Show.vue'
import meta, { Leer, Voll } from './Show.stories'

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
    it('leads with the overdue task and shows the shoot status one click away', async () => {
        const html = await render()

        for (const title of ['Termine', 'Aufgaben', 'Zahlungen', 'Kunde', 'Unterlagen']) {
            expect(html).toContain(title)
        }
        expect(html).not.toContain('Nächster Schritt')
        expect(html).toMatch(/<button[^>]*>(<!--[^>]*-->)*Fotografiert(<!--[^>]*-->)*<\/button>/)
    })

    it('calls the primary contact from the head when a payment is late', async () => {
        const header = meta.args!.header!
        const plan = { installments: [{ id: 'i1', amount: 100, dueOn: '2026-10-01', isLate: true }] }
        const html = await render(meta.args, { header: { ...header, paymentPlan: plan } })

        expect(html).toMatch(/<a [^>]*href="tel:\d+"[^>]*>(<!--[^>]*-->)*Anrufen/)
    })

    it('offers to invoice the rate that is due, in the head', async () => {
        const header = meta.args!.header!
        const due = new Date(Date.now() - 3 * 86_400_000).toISOString().slice(0, 10)
        const plan = { total: 100, openTotal: 100, settledOn: null, installments: [{ id: 'i1', label: 'Anzahlung', amount: 100, dueOn: due, status: 'scheduled', statusLabel: 'Geplant', invoiceId: null, invoiceNumber: null, isLate: true }] }
        const html = await render(meta.args, { header: { ...header, canManagePaymentPlan: true, paymentPlan: plan } })

        expect(html).toMatch(/<button[^>]*>(<!--[^>]*-->)*Rechnung stellen(<!--[^>]*-->)*<\/button>/)
        expect(html).toContain('Keine Rechnung')
    })

    it('offers a payment plan only while the server allows one', async () => {
        const header = meta.args!.header!
        const button = /<button[^>]*>(<!--[^>]*-->)*Zahlungsplan anlegen(<!--[^>]*-->)*<\/button>/

        expect(await render(meta.args, { header: { ...header, paymentPlan: null, canCreatePaymentPlan: true } })).toMatch(button)
        expect(await render(meta.args, { header: { ...header, paymentPlan: null, canCreatePaymentPlan: false } })).not.toMatch(button)
    })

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

        for (const [openTotal, share] of [[100, '0 %'], [0, '100 %']] as const) {
            const plan = { total: 100, openTotal, settledOn: null, installments: [rate], offers: [], hints: [] }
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

    it('lists the contacts with tel and mailto links and draws no rail', async () => {
        const html = await render()

        expect(html).toContain('href="tel:017628419930"')
        expect(html).toContain('href="mailto:jana.rahn@posteo.de"')
        expect(html).not.toContain('<aside')
    })

    it('carries the portal switch in the head', async () => {
        expect(await render()).toContain('id="portal-visible"')
    })

    it('caps long lists and names the rest', async () => {
        const html = await render(meta.args as never, Voll.args)

        expect(html).toContain('Alle 14 ansehen')
        expect(html).toContain('Alle anzeigen')
        expect(html.match(/Termin \d+ mit/g)).toHaveLength(4)
    })

    it('edits contact roles and notes on the overview', async () => {
        const html = await render()

        expect(html).toContain('Bearbeiten')
        expect(html).toContain('>Erweitert<')
    })

    it('swaps empty cards for the tile row and asks for the inquiry text', async () => {
        const html = await render(meta.args as never, Leer.args)

        expect(html).not.toContain('Nächster Schritt')
        expect(html).toContain('Fragebogen</a>')
        expect(html).toContain('placeholder="Anfragetext"')
    })
})
