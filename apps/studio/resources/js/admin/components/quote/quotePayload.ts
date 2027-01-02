import { centsToEuros, eurosToCents, formatDiscount, isInvalidEuro, parseDiscount, validCents } from '@/lib/money'
import type { TaxCategory } from '@/lib/taxCategory'

export type PricingMode = 'classic' | 'choice'

/** A position is the same thing in both modes (spec §4.2/§4.3) — one shape, one list. */
export type QuoteRow = {
  id?: string
  title: string
  description: string
  quantity: number
  unitPrice: string
  discount: string
  taxCategory: TaxCategory
  /** Imports keep the percentage on the paper, null = the document's rate. */
  vatRate?: number | null
  selectable: boolean
  selected: boolean
  outcome: string
  hasImage: boolean
  /** Aus einem Paket übernommen und noch nicht gespeichert: woher das Bild kommt. */
  packageId?: string
  packageItemId?: string
  /** #480: a rate picked into an invoice — billed at its own gross, whatever the price field says. */
  installmentId?: string
  /** The line of the accepted quote this position bills, so the quote knows what is still open. */
  quoteItemId?: string
  /** The accepted hourly quote whose time this position bills. */
  timeQuoteId?: string
}

/** Ein Kontakt des Projekts, wie ihn die Empfaengerkarte waehlt (§4.4). */
export type QuoteContact = { id: string; name: string; street: string | null; postcode: string | null; city: string | null }

/** ReadQuoteWorkspace's own vatSettings — was Quote::computeVat() aus den aktuellen Studio-Einstellungen macht. */
export type VatSettings = { mode: string; rate: number; note: string | null }

/** `fixed`: the rate is an amount, not a share — written as percent 0 with the amount as its minimum, which PaymentStageSplitter already pays out as it stands. */
export type StageRow = { percent: number; label: string; minimum: string; note: string; dueOn: string; fixed: boolean }

export type SliderDraft = {
  hourlyRate: string
  minHours: number | null
  maxHours: number | null
  imagesPerHour: number | null
  hours: number | null
  stages: StageRow[]
}

export type QuoteDraft = {
  pricingMode: PricingMode
  validUntil: string
  discount: string
  discountHidden: boolean
  intro: string
  outro: string
  rows: QuoteRow[]
  slider: SliderDraft
  // Kein Feld im Editor bedient diese fünf — sie reisen nur mit, damit ein
  // Autosave sie nicht durch ihr Fehlen im Payload leerräumt.
  recipientContact: string | null
  recipientStreet: string | null
  recipientPostcode: string | null
  recipientCity: string | null
  timeTitle: string | null
  timeDescription: string | null
  timeSortOrder: number
  /** The unit the prices are typed in; absent on a paper import. */
  pricesIncludeVat?: boolean
}

export type QuotePayloadOptions = {
  canManageCatalog: boolean
}

export function validateQuoteDraft(
  draft: QuoteDraft,
  messages: { amount: string; discount: string },
  options: { includeSlider?: boolean; includeStages?: boolean } = {},
): Record<string, string> {
  const errors: Record<string, string> = {}

  if (Number.isNaN(parseDiscount(draft.discount).value)) {
    errors.discount = messages.discount
  }

  if (options.includeSlider && isInvalidEuro(draft.slider.hourlyRate)) {
    errors.hourly_rate = messages.amount
  }

  draft.rows.forEach((row, index) => {
    if (isInvalidEuro(row.unitPrice)) {
      errors[`items.${index}.unit_price`] = messages.amount
    }

    if (Number.isNaN(parseDiscount(row.discount).value)) {
      errors[`items.${index}.discount`] = messages.discount
    }
  })

  if (options.includeStages) {
    draft.slider.stages.forEach((stage, index) => {
      if (isInvalidEuro(stage.minimum)) {
        errors[`stages.${index}.minimum`] = messages.amount
      }
    })
  }

  return errors
}

/**
 * Eine Route, ein Payload, eine Zeilenliste für beide Modi. `pricing_mode`
 * kommt aus dem Feld, das der Umschalter setzt — nicht aus dem Stundensatz,
 * sonst verliert ein Auswahlangebot ohne Stundensatz seine Positionen bei
 * jeder Autospeicherung.
 */
export function buildQuotePayload(draft: QuoteDraft, options: QuotePayloadOptions) {
  const quoteDiscount = parseDiscount(draft.discount)

  const items = draft.rows.map((row) => {
    const discount = parseDiscount(row.discount)

    return {
      id: row.id,
      package_item_id: row.id ? undefined : row.packageItemId,
      title: row.title,
      description: row.description || null,
      quantity: row.quantity,
      unit_price: eurosToCents(row.unitPrice),
      discount_type: discount.type || null,
      discount_value: discount.value,
      tax_category: row.taxCategory,
      selectable: row.selectable,
      selected: row.selected,
      outcome: row.outcome || null,
    }
  })

  return {
    pricing_mode: draft.pricingMode,
    prices_include_vat: draft.pricesIncludeVat,
    valid_until: draft.validUntil || null,
    recipient_contact: draft.recipientContact,
    recipient_street: draft.recipientStreet,
    recipient_postcode: draft.recipientPostcode,
    recipient_city: draft.recipientCity,
    intro: draft.intro || null,
    outro: draft.outro || null,
    discount_type: quoteDiscount.type || null,
    discount_value: quoteDiscount.value,
    discount_hidden: draft.discountHidden,
    hourly_rate: eurosToCents(draft.slider.hourlyRate),
    min_hours: draft.slider.minHours,
    max_hours: draft.slider.maxHours,
    images_per_hour: draft.slider.imagesPerHour,
    hours: draft.slider.hours,
    time_title: draft.timeTitle,
    time_description: draft.timeDescription,
    time_sort_order: draft.timeSortOrder,
    items,
    stages: draft.slider.stages.map((stage) => ({
      percent: stage.fixed ? 0 : stage.percent,
      label: stage.label,
      minimum: validCents(stage.minimum),
      note: stage.note || null,
      due_on: stage.dueOn || null,
    })),
  }
}

export type InvoiceItemPayload = {
  title?: string
  description?: string | null
  quantity?: number
  unit_price?: number | null
  discount_type?: string | null
  discount_value?: number | null
  tax_category?: TaxCategory | null
  vat_rate?: number | null
  installment_id?: string | null
  quote_item_id?: string | null
  time_quote_id?: string | null
}

/** The inverse of the `items` buildQuotePayload writes, for an invoice draft posted earlier. */
export function rowsFromInvoiceItems(items: InvoiceItemPayload[]): QuoteRow[] {
  return items.map((item) => ({
    title: item.title ?? '',
    description: item.description ?? '',
    quantity: item.quantity ?? 1,
    unitPrice: centsToEuros(item.unit_price ?? null),
    discount: formatDiscount(item.discount_type ?? null, item.discount_value ?? null),
    taxCategory: item.tax_category ?? 'standard',
    vatRate: item.vat_rate,
    selectable: false,
    selected: false,
    outcome: '',
    hasImage: false,
    installmentId: item.installment_id ?? undefined,
    quoteItemId: item.quote_item_id ?? undefined,
    timeQuoteId: item.time_quote_id ?? undefined,
  }))
}

/** What /angebote/berechnen reads: the save payload plus the keys the figures are matched by. */
export function calculationPayload(draft: QuoteDraft, groups: (string | null | undefined)[] = []) {
  const payload = buildQuotePayload(draft, { canManageCatalog: false })

  return {
    ...payload,
    items: payload.items.map((item, index) => ({ ...item, vat_rate: draft.rows[index].vatRate ?? undefined, group: groups[index] ?? undefined })),
  }
}
