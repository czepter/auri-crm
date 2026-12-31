// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import CreditNote from './CreditNote.vue'
import meta from './CreditNote.stories'

const postSpy = vi.hoisted(() => vi.fn())
const putSpy = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  inertia.setPage({
    auth: { user: { name: 'Team Nordlicht' }, can: [] },
    nav: {},
    brand: 'Atelier Nordlicht',
    recent: [],
  }, '/rechnungen/in-5/gutschrift/neu')

  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data)
      let transformer: (d: Record<string, unknown>) => Record<string, unknown> = (d) => d
      return Object.assign(form, {
        transform: (fn: (d: Record<string, unknown>) => Record<string, unknown>) => {
          transformer = fn
          return form
        },
        post: (url: string) => {
          postSpy(url, transformer(form.data()))
        },
        put: (url: string) => {
          putSpy(url, transformer(form.data()))
        },
      })
    },
  }
})

afterEach(() => {
  document.body.innerHTML = ''
  postSpy.mockReset()
  putSpy.mockReset()
})

const settle = async () => {
  await nextTick()
  await new Promise((r) => setTimeout(r))
  await nextTick()
}

describe('CreditNote without_stripe_refund confirmation (F-06 Greta)', () => {
  it('defaults to Stripe refund, shows warning text, and requires explicit confirmation dialog before posting when without_stripe_refund is selected', async () => {
    const base = meta.args!.invoice!
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: true },
        creditable: 68_500,
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, positions: [1, 2], amount: 68_500, effectiveRefundAmount: 68_500, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-ui-1',
      }),
    })
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, positions: [1, 2], amount: 68_500, effectiveRefundAmount: 68_500, over: false, stripeRefundAmount: null,
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Default does not show the warning text
    expect(root.textContent).not.toContain('Der Kunde bekommt über Auri kein Geld zurück')

    // Fill reason and toggle "Ohne Stripe-Erstattung"
    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Im Stripe-Dashboard erstattet'
    reason.dispatchEvent(new Event('input'))
    await settle()

    const skipLabel = [...root.querySelectorAll('label')].find((l) => l.textContent?.includes('Ohne Stripe-Erstattung'))!
    const skipBtn = skipLabel.querySelector<HTMLButtonElement>('button[role="checkbox"]')!
    skipBtn.click()
    await new Promise((r) => setTimeout(r, 180))
    await settle()

    expect(root.textContent).toContain('Der Kunde bekommt über Auri kein Geld zurück')

    // Submitting opens confirmation dialog instead of posting directly
    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).not.toHaveBeenCalled()
    const dialog = document.querySelector<HTMLElement>('[role="alertdialog"], [role="dialog"]')
    expect(dialog).not.toBeNull()
    expect(dialog!.textContent).toContain('Der Kunde bekommt über Auri kein Geld zurück')

    // Confirming inside dialog posts with without_stripe_refund: true
    const confirmBtn = [...dialog!.querySelectorAll('button')].find((b) => b.textContent?.includes('Ohne Stripe-Erstattung erstellen'))!
    confirmBtn.click()
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({ without_stripe_refund: true })

    fetchSpy.mockRestore()
    app.unmount()
  })

  it('T-F5: hides position checkbox on single-position invoices and disables submit when over creditable', async () => {
    const base = meta.args!.invoice!
    const singleItemInvoice = {
      ...base,
      hasStripePayment: false,
      items: [base.items[0]],
    }

    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: singleItemInvoice,
        creditable: 20_000,
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 20_000, creditFullRemainder: false, positions: [1], amount: 29_500, effectiveRefundAmount: 29_500, over: true, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-tf5-1',
      }),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    expect(root.querySelectorAll('table button[role="checkbox"]').length).toBe(0)
    expect(root.textContent).toContain('ganze Positionen')
    const submitBtn = root.querySelector<HTMLButtonElement>('button[type="submit"]')!
    expect(submitBtn.disabled).toBe(true)

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('T-F5: shows whole-position selection, disables submit at zero, and shows Stripe refund cap on mixed payments', async () => {
    const base = meta.args!.invoice!
    const root = document.createElement('div')
    document.body.append(root)

    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, positions: [], amount: 0, effectiveRefundAmount: 0, over: false, stripeRefundAmount: null,
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: true },
        creditable: 68_500,
        stripeRefundable: 25_000,
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, positions: [1, 2], amount: 68_500, effectiveRefundAmount: 68_500, over: false, stripeRefundAmount: 25_000 },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-tf5-2',
      }),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    expect(root.querySelectorAll('table button[role="checkbox"]').length).toBe(base.items.length)
    expect(root.textContent).toContain('Stripe erstattet')
    expect(root.textContent).toContain('250,00')

    for (const cb of root.querySelectorAll<HTMLButtonElement>('table button[role="checkbox"]')) {
      cb.click()
    }
    await new Promise((r) => setTimeout(r, 180))
    await settle()
    expect(root.querySelector<HTMLButtonElement>('button[type="submit"]')!.disabled).toBe(true)

    fetchSpy.mockRestore()
    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('M-01: posts selected positions, disables already-credited positions, and warns on unallocated legacy credit notes', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1 },
      { ...base.items[1], position: 2 },
    ]
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 39_000,
        creditedPositions: [1],
        unallocatedCreditAmount: 10_000,
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 39_000, creditFullRemainder: false, positions: [2], amount: 39_000, effectiveRefundAmount: 39_000, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-m01-ui',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Legacy unallocated warning alert shown (100,00 €)
    expect(root.textContent).toContain('100,00')
    expect(root.textContent).toContain('Positionszuordnung')

    // First item (position 1) is disabled & unchecked; only position 2 is selected
    const checkboxes = root.querySelectorAll<HTMLButtonElement>('table button[role="checkbox"]')
    expect(checkboxes).toHaveLength(2)
    expect(checkboxes[0].disabled).toBe(true)
    expect(checkboxes[1].disabled).toBe(false)

    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Nur Album'
    reason.dispatchEvent(new Event('input'))
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({
      positions: [2],
      amount: 39_000,
    })

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('F-01 & F-04: sends 1-based positions, disables creditedPositions, and lets user credit the exact complete open remainder without any amount input field', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1 },
      { ...base.items[1], position: 2 },
    ]
    const root = document.createElement('div')
    document.body.append(root)

    // F-04: after a 150 € unallocated credit, creditable (76 €) is smaller than every open position (295 € / 390 €)
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 7_600,
        creditedPositions: [],
        unallocatedCreditAmount: 15_000,
        canCreditFullRemainder: true,
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 7_600, creditFullRemainder: true, positions: null, amount: 7_600, effectiveRefundAmount: 7_600, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-f04-rem',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // No free-amount input field on CreditNote.vue
    expect(root.querySelector('input[inputmode="decimal"], input[type="number"]')).toBeNull()
    expect(root.textContent).toContain('76,00')

    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Restbetrag ausgleichen'
    reason.dispatchEvent(new Event('input'))
    await settle()

    const submitBtn = root.querySelector<HTMLButtonElement>('button[type="submit"]')!
    expect(submitBtn.disabled).toBe(false)

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({ amount: 7_600 })
    expect(postSpy.mock.calls[0][1]).not.toHaveProperty('positions')
    expect(postSpy.mock.calls[0][1]).not.toHaveProperty('item_ids')

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('N-06: saves credit_full_remainder without positions and restores it from draft even when a smaller position fits within creditable', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1, gross: 29_500 },
      { ...base.items[1], position: 2, gross: 39_000 },
    ]
    const root = document.createElement('div')
    document.body.append(root)

    // creditable (350 €) > item 1 (295 €), so creditFullRemainder defaults to false unless draft restores it
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 35_000,
        creditedPositions: [],
        unallocatedCreditAmount: 33_500,
        canCreditFullRemainder: true,
        draft: { credit_full_remainder: true, taken: [true, true], reason: 'Restentwurf' } as never,
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-n06-draft',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Draft restored creditFullRemainder -> displayed total is 350,00 € (not 685,00 €)
    expect(root.textContent).toContain('350,00')

    // Clicking "Entwurf speichern" sends credit_full_remainder: true and omits positions
    const saveBtn = [...root.querySelectorAll('button')].find((b) => b.textContent?.includes('Entwurf speichern'))!
    saveBtn.click()
    await settle()

    expect(putSpy).toHaveBeenCalledTimes(1)
    expect(putSpy.mock.calls[0][1]).toMatchObject({ credit_full_remainder: true })
    expect(putSpy.mock.calls[0][1]).not.toHaveProperty('positions')

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('N-01: locks position selection and explains why when remainderOnly is true on a mixed-VAT invoice with unallocated credit', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1, gross: 11_900 },
      { ...base.items[1], position: 2, gross: 10_700 },
    ]
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 12_600,
        creditedPositions: [],
        unallocatedCreditAmount: 10_000,
        canCreditFullRemainder: true,
        remainderOnly: true,
        draft: null,
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-cn-n01-remonly',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Explains why positions cannot be selected, hides all position checkboxes, and submits exact remainder without positions
    expect(root.textContent).toContain('gemischten Steuersätzen')
    const checkboxes = root.querySelectorAll<HTMLButtonElement>('table button[role="checkbox"]')
    expect(checkboxes).toHaveLength(0)

    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Rest nach Altgutschrift'
    reason.dispatchEvent(new Event('input'))
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({ amount: 12_600 })
    expect(postSpy.mock.calls[0][1]).not.toHaveProperty('positions')

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('X-Greta & F-03: hides position selection on mixed-VAT (remainderOnly) invoices and passes refund_token in preview requests', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1, gross: 11_900 },
      { ...base.items[1], position: 2, gross: 10_700 },
    ]
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('<p>Vorschau</p>', { status: 200 }))
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 22_600,
        creditedPositions: [],
        unallocatedCreditAmount: 0,
        canCreditFullRemainder: true,
        remainderOnly: true,
        draft: null,
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-preview-f03',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Mixed-VAT invoice offers NO position checkboxes at all
    expect(root.querySelectorAll('table button[role="checkbox"]')).toHaveLength(0)

    // Switching to Vorschau posts refund_token in the preview payload
    const previewRadio = root.querySelector<HTMLInputElement>('input[type="radio"][value="preview"]')!
    previewRadio.checked = true
    previewRadio.dispatchEvent(new Event('change', { bubbles: true }))
    await new Promise((r) => setTimeout(r, 450))
    await settle()

    expect(fetchSpy).toHaveBeenCalled()
    const body = JSON.parse(String(fetchSpy.mock.calls[0][1]?.body ?? '{}'))
    expect(body).toMatchObject({ amount: 22_600, refund_token: 'tok-preview-f03' })
    expect(body).not.toHaveProperty('positions')

    fetchSpy.mockRestore()
    app.unmount()
  })

  it('Order cancellation mode: enters partial refund on open partial rate, shows total gross + unpaid void note, and posts amount + refund_amount', async () => {
    const base = meta.args!.invoice!
    const root = document.createElement('div')
    document.body.append(root)

    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      creditFreeOnly: false, refundAmount: 12_000, creditFullRemainder: false, positions: null, amount: 42_000, effectiveRefundAmount: 12_000, over: false, stripeRefundAmount: null,
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: true },
        creditable: 20_000,
        isOrderCancelled: true,
        unpaidPartialAmount: 30_000,
        stripeRefundable: 20_000,
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 20_000, creditFullRemainder: false, positions: null, amount: 50_000, effectiveRefundAmount: 20_000, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st-ui-1',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    expect(root.textContent).toContain('300,00')
    const refundInput = root.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    expect(refundInput.value).toBe('200.00')

    refundInput.value = '120.00'
    refundInput.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r, 180))
    await settle()

    // Document total = 300 € unpaid + 120 € refund = 420,00 € (returned by server)
    expect(root.textContent).toContain('420,00')

    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Auftragsstorno Teil-Erstattung'
    reason.dispatchEvent(new Event('input'))
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({
      amount: 42_000,
      refund_amount: 12_000,
    })
    expect(postSpy.mock.calls[0][1]).not.toHaveProperty('positions')

    fetchSpy.mockRestore()
    app.unmount()
  })

  it('Fund 1: credits open unpaid free positions on a cancelled order with refund_amount 0 without touching plan-rate Einbehalt', async () => {
    const base = meta.args!.invoice!
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: true },
        creditable: 8_000,
        isOrderCancelled: true,
        unpaidPartialAmount: 0,
        unpaidFreeAmount: 11_900,
        unpaidFreePositions: [2],
        stripeRefundable: 8_000,
        draft: null,
        draftState: { creditFreeOnly: true, refundAmount: 8_000, creditFullRemainder: false, positions: null, amount: 11_900, effectiveRefundAmount: 0, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st14-free',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    expect(root.textContent).toContain('119,00')
    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Anfahrt entfällt'
    reason.dispatchEvent(new Event('input'))
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({
      amount: 11_900,
      refund_amount: 0,
      positions: [2],
    })

    app.unmount()
  })

  it('Fund 4: saveDraft stores credit_free_only with refund_amount 0 when freeOnlyActive and restores unchecked draft state on reopen', async () => {
    const base = meta.args!.invoice!
    const root = document.createElement('div')
    document.body.append(root)

    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false },
        creditable: 8_000,
        isOrderCancelled: true,
        unpaidPartialAmount: 0,
        unpaidFreeAmount: 11_900,
        unpaidFreePositions: [2],
        draft: null,
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st20-draft',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    const saveBtn = Array.from(root.querySelectorAll('button')).find((b) => b.textContent?.includes('Entwurf speichern'))!
    saveBtn.click()
    await settle()

    expect(putSpy).toHaveBeenCalledTimes(1)
    expect(putSpy.mock.calls[0][1]).toMatchObject({
      credit_free_only: true,
      positions: [2],
      refund_amount: null,
    })

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()

    // Reopening with draft.credit_free_only === false keeps Einbehalt mode active (80,00 €) instead of resetting to freeOnlyActive
    const root2 = document.createElement('div')
    document.body.append(root2)
    const app2 = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false },
        creditable: 8_000,
        isOrderCancelled: true,
        unpaidPartialAmount: 0,
        unpaidFreeAmount: 11_900,
        unpaidFreePositions: [2],
        draft: { credit_free_only: false, refund_amount: 8_000, reason: 'Einbehalt Entwurf' },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st20-draft-2',
      } as never),
    })
    app2.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app2.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root2)
    await settle()

    expect(root2.textContent).toContain('80,00')
    expect(root2.querySelector('input[inputmode="decimal"]')).not.toBeNull()
    await new Promise((r) => setTimeout(r, 30))
    app2.unmount()
  })

  it('Fund 4 (Review): keeps Einbehalt refund input at creditable (80,00) and submit enabled when unchecking creditFreeOnly on a saved free-only draft', async () => {
    const base = meta.args!.invoice!
    const root = document.createElement('div')
    document.body.append(root)

    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      creditFreeOnly: false, refundAmount: 8_000, creditFullRemainder: false, positions: null, amount: 8_000, effectiveRefundAmount: 8_000, over: false, stripeRefundAmount: null,
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false },
        creditable: 8_000,
        isOrderCancelled: true,
        unpaidPartialAmount: 0,
        unpaidFreeAmount: 11_900,
        unpaidFreePositions: [2],
        draft: { credit_free_only: true, positions: [2], refund_amount: 0, reason: 'Anfahrt Entwurf' },
        draftState: { creditFreeOnly: true, refundAmount: 8_000, creditFullRemainder: false, positions: null, amount: 11_900, effectiveRefundAmount: 0, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st25-reopen',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Uncheck "Nur offene freie Positionen ohne Erstattung gutschreiben"
    const toggle = root.querySelector<HTMLButtonElement>('[role="checkbox"]')!
    toggle.click()
    await new Promise((r) => setTimeout(r, 180))
    await settle()

    const refundInput = root.querySelector<HTMLInputElement>('input[inputmode="decimal"]')!
    const submitBtn = root.querySelector<HTMLButtonElement>('button[type="submit"]')!

    expect(refundInput.value).toBe('80.00')
    expect(submitBtn.disabled).toBe(false)

    fetchSpy.mockRestore()
    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('Fund 3 (Review): uses server-resolved draftState.amount and draftState.creditFullRemainder directly on initial render', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1, gross: 29_500 },
      { ...base.items[1], position: 2, gross: 39_000 },
    ]
    const root = document.createElement('div')
    document.body.append(root)

    // Server resolves creditFullRemainder: true and amount: 7_600 even though draft omits credit_full_remainder
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 7_600,
        creditedPositions: [],
        unallocatedCreditAmount: 60_900,
        canCreditFullRemainder: true,
        draft: { reason: 'REST Entwurf' },
        draftState: { creditFreeOnly: false, refundAmount: 7_600, creditFullRemainder: true, amount: 7_600 },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st27-server-amount',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Even when server draftState overrides initial amount (e.g. 12_345 for proof of server-source), UI displays draftState.amount directly
    expect(root.textContent).toContain('76,00')

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()

    const root2 = document.createElement('div')
    document.body.append(root2)
    const app2 = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 35_000,
        creditedPositions: [],
        canCreditFullRemainder: true,
        draft: { reason: 'Server Vorgabe' },
        draftState: { creditFreeOnly: false, refundAmount: 35_000, creditFullRemainder: false, amount: 29_500 },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-st27-server-amount-2',
      } as never),
    })
    app2.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app2.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root2)
    await settle()

    // Without server draftState.amount, client would sum both items (685,00 €); with draftState.amount, renders exact server 295,00 €
    expect(root2.textContent).toContain('295,00')
    expect(root2.textContent).not.toContain('685,00')

    await new Promise((r) => setTimeout(r, 30))
    app2.unmount()
  })

  it('VP1 (Fund 1): posts pending attempt positions and amount without over-refunding full invoice total', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1, gross: 29_500 },
      { ...base.items[1], position: 2, gross: 39_000 },
    ]
    const root = document.createElement('div')
    document.body.append(root)

    // Reproduces Run-3 VP1: pendingPositions = [1] with server-resolved draftState
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: true, items: itemsWithPositions as never },
        creditable: 68_500,
        creditedPositions: [],
        pendingPositions: [1],
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, amount: 68_500 },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-vp1-pending',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Retry offener Versuch'
    reason.dispatchEvent(new Event('input'))
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({
      positions: [1],
      refund_token: 'tok-vp1-pending',
    })
    expect(postSpy.mock.calls[0][1].amount).not.toBe(68_500)

    await new Promise((r) => setTimeout(r, 30))
    app.unmount()
  })

  it('Fund 5 (Review): fetches server-computed amount on user interaction and treats draft positions: [] as unchecked/0', async () => {
    const base = meta.args!.invoice!
    const itemsWithPositions = [
      { ...base.items[0], position: 1, gross: 29_500 },
      { ...base.items[1], position: 2, gross: 39_000 },
    ]

    // Part A: draft: { positions: [] } leaves all checkboxes unchecked and renders 0,00 €
    const rootEmpty = document.createElement('div')
    document.body.append(rootEmpty)
    const appEmpty = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 68_500,
        creditedPositions: [],
        draft: { positions: [], reason: 'Leer' },
        draftState: { creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, positions: [], amount: 0, effectiveRefundAmount: 0, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-f5-empty',
      } as never),
    })
    appEmpty.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    appEmpty.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(rootEmpty)
    await settle()

    const emptyBoxes = [...rootEmpty.querySelectorAll<HTMLButtonElement>('table button[role="checkbox"]')]
    expect(emptyBoxes).toHaveLength(2)
    expect(emptyBoxes.every((b) => b.getAttribute('aria-checked') === 'false')).toBe(true)
    expect(rootEmpty.textContent).toContain('0,00')
    await new Promise((r) => setTimeout(r, 30))
    appEmpty.unmount()

    // Part B: toggling a position queries server /gutschrift/berechnen and renders & posts the exact server sentinel (123,45 €) instead of client math (295,00 €)
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      creditFreeOnly: false,
      refundAmount: 12_345,
      creditFullRemainder: false,
      positions: [1],
      amount: 12_345,
      effectiveRefundAmount: 12_345,
      over: false,
      stripeRefundAmount: null,
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }))

    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({
      render: () => h(CreditNote, {
        invoice: { ...base, hasStripePayment: false, items: itemsWithPositions as never },
        creditable: 68_500,
        creditedPositions: [],
        draft: null,
        draftState: { creditFreeOnly: false, refundAmount: 68_500, creditFullRemainder: false, positions: [1, 2], amount: 68_500, effectiveRefundAmount: 68_500, over: false, stripeRefundAmount: null },
        studioName: 'Atelier Nordlicht',
        refundToken: 'tok-f5-live',
      } as never),
    })
    app.config.globalProperties.$page = { url: '/rechnungen/in-5/gutschrift/neu', props: { brand: 'Atelier Nordlicht' } } as never
    app.use(createI18n({ legacy: false, locale: 'de', messages: { de } })).mount(root)
    await settle()

    // Uncheck position 2 -> must ask server instead of computing 295,00 € in client
    const checkboxes = root.querySelectorAll<HTMLButtonElement>('table button[role="checkbox"]')
    checkboxes[1].click()
    await new Promise((r) => setTimeout(r, 250))
    await settle()

    expect(fetchSpy).toHaveBeenCalled()
    expect(String(fetchSpy.mock.calls[0][0])).toContain('/rechnungen/in-5/gutschrift/berechnen')
    expect(root.textContent).toContain('123,45')

    const reason = root.querySelector<HTMLTextAreaElement>('textarea')!
    reason.value = 'Server Betrag'
    reason.dispatchEvent(new Event('input'))
    await settle()

    root.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()

    expect(postSpy).toHaveBeenCalledTimes(1)
    expect(postSpy.mock.calls[0][1]).toMatchObject({
      positions: [1],
      amount: 12_345,
    })

    fetchSpy.mockRestore()
    app.unmount()
  })
})
