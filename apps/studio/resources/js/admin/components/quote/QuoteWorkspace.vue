<script setup lang="ts">
import type { TaxCategory } from '@/lib/taxCategory'
import { computed, nextTick, provide, reactive, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import QuoteEditor from '@/admin/components/quote/QuoteEditor.vue'
import QuoteItemList from '@/admin/components/quote/QuoteItemList.vue'
import StoredSheetPane from '@/admin/components/document/StoredSheetPane.vue'
import Card from '@/ui/page/Card.vue'
import { PreviewOverlay } from '@/ui/preview-overlay'
import { debounced, type SaveState } from '@/admin/lib/autosave'
import { EDITOR_FLUSHES } from '@/admin/lib/editorFlush'
import { buildQuotePayload, validateQuoteDraft, type QuoteContact, type QuoteDraft, type QuoteRow, type VatSettings } from '@/admin/components/quote/quotePayload'
import { centsToEuros, eurosToCents, formatDiscount, formatEuros, formatPercent } from '@/lib/money'
import { dayWithWeekday } from '@/admin/lib/dates'
import { INVOICE_CHIP } from '@/admin/lib/invoiceStatus'
import { quoteTone, quoteTitle } from '@/admin/lib/quoteDisplay'
import { summaryRows } from '@/admin/lib/quoteSummary'
import Chip, { type ChipTone } from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { DatePicker } from '@/ui/date-picker'
import { Label } from '@/ui/label'
import { useI18n } from 'vue-i18n'
import QuoteActions from '@/admin/components/quote/QuoteActions.vue'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import PaymentPlanDialog from '@/admin/components/payments/PaymentPlanDialog.vue'
import Empty from '@/ui/page/Empty.vue'

const props = withDefaults(
  defineProps<{
    projectId: string
    canManageQuotes: boolean
    canManagePaymentPlan: boolean
    quotes: App.Quotes.Data.QuoteData[]
    packages: App.Catalog.Data.PackageData[]
    catalogItems: App.Catalog.Data.CatalogItemData[]
    contacts: QuoteContact[]
    canManageCatalog: boolean
    paymentPlan: App.Payments.Data.PaymentPlanData | null
    paymentPlanQuote?: App.Payments.Data.QuoteOfferData | null
    vatSettings: VatSettings
    // The prop a partial reload asks for: the lead screen carries all of this
    // under one key.
    only?: string[]
    // False on a quote's own page: its PageHead already carries the title,
    // status and actions this header would repeat.
    showHeader?: boolean
  }>(),
  { only: () => ['quotes'], showHeader: true },
)

const { t } = useI18n()

const previewing = defineModel<boolean>('previewing', { default: false })

function draftOf(quote: App.Quotes.Data.QuoteData): QuoteDraft {
  return {
    pricingMode: quote.pricingMode as QuoteDraft['pricingMode'],
    validUntil: quote.validUntil ?? '',
    discount: formatDiscount(quote.discountType, quote.discountValue),
    discountHidden: quote.discountHidden,
    intro: quote.intro ?? '',
    outro: quote.outro ?? '',
    recipientContact: quote.recipientContact,
    recipientStreet: quote.recipientStreet,
    recipientPostcode: quote.recipientPostcode,
    recipientCity: quote.recipientCity,
    timeTitle: quote.timeTitle,
    timeDescription: quote.timeDescription,
    timeSortOrder: quote.timeSortOrder,
    // Eine Liste für beide Modi (§4.2): Menge und Rabatt gelten überall,
    // "Im Portal" ist nur in Auswahl bedienbar, aber jede Zeile trägt es.
    rows: quote.items.map((item) => ({
      id: item.id,
      title: item.title,
      description: item.description ?? '',
      quantity: item.quantity,
      unitPrice: centsToEuros(item.unitPrice),
      discount: formatDiscount(item.discountType, item.discountValue),
      taxCategory: (item.taxCategory ?? 'standard') as TaxCategory,
      selectable: item.selectable,
      selected: item.selected,
      outcome: item.outcome ?? '',
      hasImage: item.hasImage,
    })),
    pricesIncludeVat: quote.pricesIncludeVat,
    slider: {
      hourlyRate: centsToEuros(quote.hourlyRate),
      minHours: quote.minHours,
      maxHours: quote.maxHours,
      imagesPerHour: quote.imagesPerHour,
      hours: quote.hours,
      stages: quote.paymentStages.map((stage) => ({
        percent: stage.percent,
        label: stage.label,
        minimum: centsToEuros(stage.minimum) || '',
        note: stage.note ?? '',
        dueOn: stage.dueOn ?? '',
        fixed: stage.percent === 0 && stage.minimum > 0,
      })),
    },
  }
}

// Keyed by quote id and filled on demand rather than built once at setup: a
// partial reload that adds a quote used to leave the map behind.
const drafts = reactive<Record<string, QuoteDraft>>({})

watch(
  () => props.quotes,
  (quotes) => {
    for (const quote of quotes) {
      if (quote.status === 'draft' && !drafts[quote.id]) {
        drafts[quote.id] = draftOf(quote)
      }
    }
  },
  { immediate: true, deep: false },
)

// Ohne sie läuft jede weitere Taste in dieselbe 422 und das Getippte ist beim
// Neuladen weg.
const saveErrors = reactive<Record<string, string | null>>({})
const errorBags = reactive<Record<string, Record<string, string>>>({})

const state = ref<SaveState>('saved')
const pending = new Set<string>()
const inFlight = new Set<Promise<boolean>>()
const editorFlushes = new Set<() => Promise<void>>()
provide(EDITOR_FLUSHES, editorFlushes)

function flush(quoteId: string): Promise<boolean> {
  pending.delete(quoteId)
  const draft = drafts[quoteId]
  const clientErrors = validateQuoteDraft(
    draft,
    { amount: t('common.invalid.amount'), discount: t('common.invalid.discount') },
    { includeSlider: draft.pricingMode === 'choice', includeStages: true },
  )

  if (Object.keys(clientErrors).length > 0) {
    saveErrors[quoteId] = Object.values(clientErrors)[0] ?? null
    errorBags[quoteId] = clientErrors
    state.value = 'error'
    return Promise.resolve(false)
  }

  const payload = buildQuotePayload(draft, { canManageCatalog: props.canManageCatalog })
  const sent = [...draft.rows]

  let saved = false
  let done!: (ok: boolean) => void
  const request = new Promise<boolean>((resolve) => (done = resolve))
  inFlight.add(request)

  router.patch(`/angebote/${quoteId}`, payload, {
    // Die Zeile, in der getippt wird, überlebt die Antwort; zurück kommen nur
    // die serverseitig gerechneten Summen.
    preserveScroll: true,
    preserveState: true,
    only: props.only,
    onStart: () => (state.value = 'saving'),
    onSuccess: () => {
      adoptIds(quoteId, sent)
      saveErrors[quoteId] = null
      errorBags[quoteId] = {}
      state.value = 'saved'
      saved = true
    },
    onError: (errors) => {
      saveErrors[quoteId] = Object.values(errors)[0] ?? null
      errorBags[quoteId] = errors
      state.value = 'error'
    },
    onFinish: () => {
      inFlight.delete(request)
      done(saved)
    },
  })

  return request
}

// Der Server behält die Reihenfolge, also gehört die i-te Zeile zur i-ten gesendeten.
function adoptIds(quoteId: string, sent: QuoteRow[]) {
  const items = props.quotes.find((quote) => quote.id === quoteId)?.items ?? []

  sent.forEach((row, index) => {
    if (row.id || !items[index]) return

    Object.assign(row, { id: items[index].id, hasImage: items[index].hasImage, packageId: undefined, packageItemId: undefined })
  })
}

const autosave = debounced(flush, 600)

function save(quoteId: string) {
  pending.add(quoteId)
  state.value = 'dirty'
  autosave(quoteId)
}

/** True once everything typed so far is stored. */
async function saveNow(): Promise<boolean> {
  await Promise.all([...editorFlushes].map((flushEditor) => flushEditor()))
  await nextTick()
  autosave.cancel()

  const results = await Promise.all(inFlight)
  // One after the other: a second visit would cancel the first.
  for (const quoteId of [...pending]) results.push(await flush(quoteId))

  return results.every(Boolean)
}

const sections: Record<string, HTMLElement | null> = {}

async function focusFirstError() {
  previewing.value = false
  await nextTick()

  const section = sections[props.quotes.find((quote) => saveErrors[quote.id])?.id ?? '']
  const field = section?.querySelector<HTMLElement>('[aria-invalid="true"]')

  // Positionen und die übrigen Felder markieren sich bei Serverfehlern nicht.
  if (field) field.focus()
  else section?.querySelector('[data-save-error]')?.scrollIntoView({ block: 'center' })
}

defineExpose({ state, saveNow, focusFirstError })

function create() {
  router.post(`/auftraege/${props.projectId}/angebote`, {}, { preserveScroll: true })
}

const RATE_CHIP: Record<string, ChipTone> = { scheduled: 'neutral', invoiced: 'warn', partial: 'warn', paid: 'success', credited: 'success', cancelled: 'neutral' }

const canCreateManualPlan = computed(() =>
  !props.paymentPlan
  && props.canManagePaymentPlan
  && !(props.paymentPlanQuote && props.paymentPlanQuote.gross > 0 && props.paymentPlanQuote.open <= 0),
)

const planForm = useForm({
  total: props.paymentPlanQuote && props.paymentPlanQuote.open > 0 ? centsToEuros(props.paymentPlanQuote.open) : '',
  installments: [{ due_on: '' }],
})

// #480: a Gutschrift belongs to the invoice, and an invoice can carry several rates.
const creditNotes = computed(() => {
  const seen = new Set<string>()

  return (props.paymentPlan?.installments ?? []).flatMap((installment) => installment.creditNotes
    .filter((note) => !seen.has(note.id) && seen.add(note.id))
    .map((note) => ({ note, invoiceId: installment.invoiceId })))
})

function createPlan() {
  const total = eurosToCents(planForm.total)

  if (total === null || Number.isNaN(total)) {
    planForm.setError('total', t('common.invalid.amount'))
    return
  }

  planForm.clearErrors('total')

  planForm
    .transform((data) => ({ ...data, total }))
    .post(`/auftraege/${props.projectId}/zahlungsplan`, { preserveScroll: true })
}

/** Zugeklappt trägt die Karte, was am Ende unter dem Strich steht. */
function totalOf(quote: App.Quotes.Data.QuoteData): string {
  const rows = summaryRows(quote)

  return rows[rows.length - 1].value
}
</script>

<template>
  <!-- Ein ersetztes Angebot rendert in derselben Schleife, statt versteckt zu
       werden oder zu 404en: Project::quotes() gibt jedes Angebot zurück, und
       dieser Abschnitt ist, was "bleibt erreichbar und liest sich als
       ersetzt" hier heisst. -->
  <template v-for="quote in quotes" :key="quote.id">
    <!-- Editing stays behind canManageQuotes and behind status === 'draft'
         — the UI half of Q-06's immutability rule, Quote::booted()'s guard
         being the half that still holds even if this condition were ever
         wrong or bypassed. Ein Entwurf ist das Werkzeug selbst und steht
         offen da; erst ab Versendet wird er zur zuklappbaren Karte. -->
    <section v-if="canManageQuotes && quote.status === 'draft' && drafts[quote.id]" :ref="(el) => (sections[quote.id] = el as HTMLElement | null)" class="mt-4 first:mt-0">
      <header v-if="showHeader" class="mb-4 flex flex-wrap items-center gap-2">
        <h2 class="m-0 text-body  font-semibold ">{{ quoteTitle(quote, t) }}</h2>
        <Chip :tone="quoteTone(quote.status)">{{ quote.statusLabel }}</Chip>
        <QuoteActions :project-id="projectId" :quote="quote" :can-manage-quotes="canManageQuotes" :before-send="saveNow" />
      </header>

      <QuoteEditor
        v-model="drafts[quote.id]"
        :quote-id="quote.id"
        :quote="quote"
        :can-manage-catalog="canManageCatalog"
        :packages="packages"
        :catalog-items="catalogItems"
        :contacts="contacts"
        :vat-settings="vatSettings"
        :previewing="previewing"
        :errors="errorBags[quote.id]"
        @change="save(quote.id)"
      >
        <template v-if="quote.id === quotes[0].id" #top><slot name="top" /></template>
      </QuoteEditor>

      <p v-if="saveErrors[quote.id]" data-save-error class="mt-2 text-small text-destructive">{{ saveErrors[quote.id] }}</p>
    </section>

  <div v-else class="mt-4 flex flex-wrap items-start gap-6 first:mt-0">
    <Card
      class="w-[640px] max-w-full flex-none"
      :default-open="quote.status !== 'superseded'"
      :summary="totalOf(quote)"
      :title="quoteTitle(quote, t)"
    >
      <template v-if="showHeader" #action>
        <Chip :tone="quoteTone(quote.status)">{{ quote.statusLabel }}</Chip>
        <span v-if="quote.sentChannel" class="text-small text-ink-2">
          {{ quote.sentChannel === 'mail' ? $t('quotes.sentByMail') : $t('quotes.sentBySelf') }}
        </span>

        <QuoteActions :project-id="projectId" :quote="quote" :can-manage-quotes="canManageQuotes" :before-send="saveNow" />
      </template>

        <p v-if="quote.intro" class="mb-4 text-small  whitespace-pre-line">{{ quote.intro }}</p>

        <QuoteItemList :quote="quote" />

        <div
          v-for="(row, index) in summaryRows(quote)"
          :key="`${row.label}-${index}`"
          class="flex gap-2 py-2"
          :class="row.last ? 'mt-2 pt-2 font-semibold border-t border-border' : 'text-small'"
        >
          <span class="flex-1" :class="{ 'text-body': row.last }">
            {{ row.rate === undefined ? $t(row.label) : $t('quotes.vat', { rate: formatPercent(row.rate) }) }}
          </span>
          <span class="w-[110px] flex-none text-right tabular-nums" :class="{ 'text-body': row.last }">{{ row.value }}</span>
        </div>

        <!-- Q-04: nur ein bereits versendetes Angebot trägt den §19-Satz —
             ein Entwurf hat kein vatMode. -->
        <p v-if="quote.vatMode === 'small_business'" class="mt-2 text-small  text-ink-2">
          {{ quote.vatNote }}
        </p>

        <p v-if="quote.outro" class="mt-4 text-small  whitespace-pre-line">{{ quote.outro }}</p>
    </Card>

    <!-- Same 1180px column threshold QuoteEditor uses for its own preview
         column — StoredSheetPane carries its own header (label, zoom
         toggle), so no Card wrapper here repeats "Vorschau" above it. -->
    <PreviewOverlay
      v-if="quote.status !== 'draft'"
      :min="1180"
      :label="$t('common.preview')"
      wrapper-class="sticky top-6 h-fit min-w-[420px] flex-1 self-start surface-card px-6 py-4"
    >
      <StoredSheetPane :url="`/angebote/${quote.id}/vorschau`" />
    </PreviewOverlay>
  </div>
  </template>

  <Card
    v-if="paymentPlan || canManagePaymentPlan"
    class="mt-4"
    :title="$t('payments.title')"
    :summary="paymentPlan ? $t('payments.open', { amount: formatEuros(paymentPlan.openTotal) }) : null"
  >
    <template v-if="canManagePaymentPlan && paymentPlan && !paymentPlan.settledOn" #action>
      <PaymentPlanDialog :plan="paymentPlan" />
    </template>

    <div
      v-for="installment in paymentPlan?.installments ?? []"
      :key="installment.id"
      class="flex items-center gap-2 py-2 text-small"
    >
      <span class="w-[110px] flex-none text-ink-2">{{ dayWithWeekday(installment.payableOn) }}</span>
      <span class="flex-1">{{ installment.label }}</span>
      <Link v-if="installment.invoiceId" class="text-small text-ink-2" :href="`/rechnungen/${installment.invoiceId}`">{{ installment.invoiceNumber }}</Link>
      <Chip v-if="installment.invoiceId && installment.status !== 'cancelled'" :tone="INVOICE_CHIP[installment.invoiceStatus!]">{{ installment.invoiceStatusLabel }}</Chip>
      <Chip v-else :tone="RATE_CHIP[installment.status] ?? 'neutral'">{{ installment.statusLabel }}</Chip>
      <span class="w-[110px] flex-none text-right font-semibold tabular-nums">{{ formatEuros(installment.amount) }}</span>
      <InstallmentPaidDialog
        v-if="canManagePaymentPlan && !installment.invoiceId && installment.status !== 'cancelled' && installment.remaining > 0"
        :installment-id="installment.id"
        :subject="installment.label"
        :remaining="installment.remaining"
      />
    </div>

    <div
      v-for="note in creditNotes"
      :key="note.note.id"
      class="flex items-center gap-2 py-2 text-small text-ink-2"
    >
      <span class="w-[110px] flex-none">{{ dayWithWeekday(note.note.issuedOn) }}</span>
      <a
        v-if="note.note.hasDocument"
        class="flex-1"
        :href="`/rechnungen/${note.invoiceId}/gutschrift/${note.note.id}`"
        target="_blank"
      >{{ $t('payments.creditNoteRow', { number: note.note.number }) }}</a>
      <span v-else class="flex-1">{{ $t('payments.creditNoteRow', { number: note.note.number }) }}</span>
      <span class="w-[110px] flex-none text-right tabular-nums">−{{ formatEuros(note.note.amount) }}</span>
    </div>

    <form v-if="canCreateManualPlan" class="mt-2 grid grid-cols-2 gap-x-4 gap-y-4 max-sm:grid-cols-1" @submit.prevent="createPlan">
      <p v-if="paymentPlanQuote?.invoiced" class="col-span-2 m-0 text-small text-ink-2 [overflow-wrap:anywhere] max-sm:col-span-1">
        {{ $t('quotePayments.billed', { number: paymentPlanQuote.number, billed: formatEuros(paymentPlanQuote.billed), open: formatEuros(paymentPlanQuote.open) }) }}
      </p>

      <div class="flex min-w-0 flex-col gap-2">
        <Label for="plan-total">{{ $t('payments.total') }}</Label>
        <Input id="plan-total" v-model="planForm.total" class="tabular-nums" type="text" inputmode="decimal" :aria-invalid="!!planForm.errors.total || undefined" required />
        <p v-if="planForm.errors.total" role="alert" class="m-0 text-small text-destructive">{{ planForm.errors.total }}</p>
      </div>

      <div v-for="(installment, index) in planForm.installments" :key="index" class="flex min-w-0 flex-col gap-2">
        <Label :for="`plan-due-${index}`">{{ $t('payments.dueOn') }}</Label>
        <DatePicker :id="`plan-due-${index}`" v-model="installment.due_on" required />
      </div>

      <div class="col-span-2 flex flex-wrap items-center gap-2 max-sm:col-span-1">
        <Button type="button" variant="outline" class="max-sm:h-11" @click="planForm.installments.push({ due_on: '' })">
          {{ $t('payments.addInstallment') }}
        </Button>
        <Button type="submit" variant="outline" class="max-sm:h-11" :disabled="planForm.processing">{{ $t('payments.create') }}</Button>
      </div>

      <p v-if="planForm.errors.total ?? planForm.errors.installments" class="col-span-2 m-0 text-small text-destructive max-sm:col-span-1">
        {{ planForm.errors.total ?? planForm.errors.installments }}
      </p>
    </form>
  </Card>

  <Empty v-if="!quotes.length && !canManageQuotes" :text="$t('quotes.empty')" />
</template>
