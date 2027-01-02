<script setup lang="ts">
import { useQuoteCalculation } from '@/admin/lib/useQuoteFigures'
import { type TaxCategory } from '@/lib/taxCategory'
import { computed, onUnmounted, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import InvoiceTargetTypeahead from '@/admin/components/payments/InvoiceTargetTypeahead.vue'
import InvoicePreviewPane from '@/admin/components/payments/InvoicePreviewPane.vue'
import DocumentPaper from '@/admin/components/document/DocumentPaper.vue'
import LetterField from '@/admin/components/quote/LetterField.vue'
import QuotePositionsCard from '@/admin/components/quote/QuotePositionsCard.vue'
import { buildQuotePayload, calculationPayload, rowsFromInvoiceItems, validateQuoteDraft, type InvoiceItemPayload, type QuoteDraft, type VatSettings } from '@/admin/components/quote/quotePayload'
import InvoiceDataGate from '@/admin/pages/Settings/panes/InvoiceDataGate.vue'
import { Alert, AlertDescription } from '@/ui/alert'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { ChoiceGroup } from '@/ui/choice-group'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { centsToEuros, eurosToCents, formatDiscount, formatEuros } from '@/lib/money'
import { dayWithWeekday } from '@/admin/lib/dates'

type Rate = {
  id: string
  label: string
  amount: number
  net: number
  dueOn: string
  unclear?: boolean
  quoteId?: string | null
  doubleBilling?: { quote: string; billed: number; gross: number; excess: number } | null
}
type QuoteBilling = {
  id: string
  number: string | null
  gross: number
  freeBilled: number
  planInvoiced: number
  planScheduled: number
  planTotal: number
  alreadyBilled: number
}
type DraftPayload = {
  contact?: { name: string; email: string; street: string; postcode: string; city: string }
  issued_on?: string | null
  service_on?: string | null
  due_on?: string | null
  discount_type?: string | null
  discount_value?: number | null
  items?: InvoiceItemPayload[]
  prices_include_vat?: boolean
  intro?: string | null
  outro?: string | null
}
type QuoteLine = {
  id: string | null
  timeQuoteId?: string | null
  quoteId?: string
  title: string
  description: string | null
  quantity: number
  unitPrice: number
  discountType?: string | null
  discountValue?: number | null
  vatRate: number | null
  pricesIncludeVat?: boolean
  taxCategory: TaxCategory
}

type QuoteGap = { quote: number; invoice: number }
type QuoteNotice = 'rateIssued' | 'rateUnknown'
type QuoteOffer = { id: string; number: string | null; gross: number; notice: QuoteNotice | null; gap: QuoteGap | null }

const props = defineProps<{
  rates: Record<string, Rate[]>
  quoteLines: Record<string, QuoteLine[]>
  quoteNotices: Record<string, QuoteNotice>
  quoteGap: Record<string, QuoteGap>
  quoteOffers: Record<string, QuoteOffer[]>
  quoteBilling?: Record<string, QuoteBilling[]>
  billable: App.Crm.Data.CaseSuggestionData[]
  project: App.Crm.Data.CaseSuggestionData | null
  packages: App.Catalog.Data.PackageData[]
  catalogItems: App.Catalog.Data.CatalogItemData[]
  vatSettings: VatSettings
  serviceDates?: Record<string, string>
  intro: string
  studioSettings: App.Settings.Data.StudioSettingsData
  missingInvoiceData: string[]
  firstInvoice: boolean
  draft: { id: string; payload: DraftPayload; contact: App.Crm.Data.ContactSuggestionData | null } | null
}>()

// IssueInvoice weist eine Rechnung ohne Steuernummer ohnehin ab; das Fenster
// steht vor dem Formular statt hinter dem Absenden.
const gateOpen = ref(props.missingInvoiceData.length > 0)

const project = ref(props.project)
const saved = props.draft?.payload
const contact = ref(props.draft?.contact ?? null)
const newContact = ref(saved?.contact ?? null)
const isoDate = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
const issuedOn = ref(saved?.issued_on ?? isoDate(new Date()))
const serviceOn = ref(saved?.service_on ?? '')
const shownServiceOn = computed({
  get: () => serviceOn.value || props.serviceDates?.[project.value?.id ?? ''] || '',
  set: (date: string) => { serviceOn.value = date },
})
// The server falls back to the delivery or shoot date, so the field has to hold it before anything is issued.
watch(() => project.value?.id, (id) => {
  if (id && !props.serviceDates?.[id]) router.reload({ data: { projekt: id }, only: ['serviceDates'] })
})
const inDays = (days: number, from = issuedOn.value) => {
  const date = new Date(`${from || isoDate(new Date())}T00:00`)
  date.setDate(date.getDate() + days)

  return isoDate(date)
}
const dueOn = ref(saved ? saved.due_on ?? '' : inDays(props.studioSettings.paymentTermDays))
const TERMS = [7, 14, 30]
const term = computed({
  get: () => String(TERMS.find((days) => inDays(days) === dueOn.value) ?? ''),
  set: (days: string) => { dueOn.value = inDays(Number(days)) },
})

watch(issuedOn, (value, previous) => {
  if (!value || !previous || !dueOn.value) return

  const days = Math.round((Date.parse(dueOn.value) - Date.parse(previous)) / 86_400_000)
  dueOn.value = inDays(days, value)
})
const texts = ref({ intro: saved ? saved.intro ?? '' : props.intro, outro: saved?.outro ?? '' })
const previewing = ref(false)

// The quote's own draft shape, so the quote's builder writes the positions;
// what only a quote has stays at its empty value.
const draft = ref<QuoteDraft>({
  pricingMode: 'classic',
  validUntil: '',
  discount: formatDiscount(saved?.discount_type ?? null, saved?.discount_value ?? null),
  discountHidden: false,
  intro: '',
  outro: '',
  rows: rowsFromInvoiceItems(saved?.items ?? []),
  slider: { hourlyRate: '', minHours: null, maxHours: null, imagesPerHour: null, hours: null, stages: [] },
  recipientContact: null,
  recipientStreet: null,
  recipientPostcode: null,
  recipientCity: null,
  timeTitle: null,
  timeDescription: null,
  timeSortOrder: 0,
  pricesIncludeVat: saved?.prices_include_vat ?? props.studioSettings.pricesIncludeVat,
})

// IssueInvoice refuses a project without a usable primary contact (AURIC-357).
const recipientBlock = computed(() => {
  if (!project.value) return null
  if (project.value.contactName === null) return 'payments.issueNoRecipient'
  return project.value.contactErased ? 'payments.issueRecipientErased' : null
})

const projectRates = computed(() => (project.value ? props.rates[project.value.id] ?? [] : []))
const openRates = computed(() => projectRates.value.filter((rate) => !draft.value.rows.some((row) => row.installmentId === rate.id)))
// A rate billed after its date is payable by "Fällig am" instead (AURIC-341).
const billsLateRate = computed(() => projectRates.value.some((rate) => rate.dueOn < issuedOn.value && !openRates.value.includes(rate)))
const billsUnclearRate = computed(() => projectRates.value.some((rate) => rate.unclear && !openRates.value.includes(rate)))

const projectLines = computed(() => (project.value ? props.quoteLines[project.value.id] ?? [] : []))
const rowOf = (line: QuoteLine) =>
  draft.value.rows.find((row) => (line.id ? row.quoteItemId === line.id : row.timeQuoteId === line.timeQuoteId))
const openLines = computed(() => projectLines.value.filter((line) => !rowOf(line)))

const quoteNotice = computed(() => (project.value ? props.quoteNotices[project.value.id] : undefined))

// The totals differ only while the invoice is exactly the quote's lines.
function asTaken(lines: QuoteLine[]) {
  return !draft.value.discount
    && draft.value.rows.length === lines.length
    && lines.every((line) => {
      const row = rowOf(line)

      return !!row
        && row.quantity === line.quantity
        && eurosToCents(row.unitPrice) === line.unitPrice
        && row.discount === formatDiscount(line.discountType ?? null, line.discountValue ?? null)
        && row.taxCategory === line.taxCategory
    })
}

const quoteGap = computed(() => {
  const gap = project.value ? props.quoteGap[project.value.id] : undefined

  return gap && asTaken(projectLines.value) ? gap : undefined
})

const quoteOffers = computed(() => (project.value ? props.quoteOffers[project.value.id] ?? [] : []).map((offer) => {
  const lines = projectLines.value.filter((line) => line.quoteId === offer.id)

  return { ...offer, open: lines.filter((line) => !rowOf(line)), gap: offer.gap && asTaken(lines) ? offer.gap : null }
}))

// The accepted quote each row bills a line of; null for a rate and for a free position.
const rowQuotes = computed(() => {
  const quoteByItem = new Map<string, string>()
  const quoteByTime = new Map<string, string>()

  for (const line of projectLines.value) {
    if (!line.quoteId) continue
    if (line.id) quoteByItem.set(line.id, line.quoteId)
    if (line.timeQuoteId) quoteByTime.set(line.timeQuoteId, line.quoteId)
  }

  return draft.value.rows.map((row) => row.installmentId
    ? null
    : (row.quoteItemId ? quoteByItem.get(row.quoteItemId) : undefined) ?? (row.timeQuoteId ? quoteByTime.get(row.timeQuoteId) : undefined) ?? null)
})

const addedFree = useQuoteCalculation(() => (rowQuotes.value.some(Boolean) ? calculationPayload(draft.value, rowQuotes.value) : { items: [] }))

const doubleBillingWarnings = computed(() => {
  if (!project.value) return []

  const billing = props.quoteBilling?.[project.value.id] ?? []
  const pickedQuotes = new Set(draft.value.rows.flatMap((row) => {
    const quoteId = row.installmentId ? projectRates.value.find((candidate) => candidate.id === row.installmentId)?.quoteId : null

    return quoteId ? [quoteId] : []
  }))
  const addedFreeByQuote = addedFree.value?.figures.groups ?? {}

  return billing.flatMap((summary) => {
    const added = addedFreeByQuote[summary.id] ?? 0
    const touches = added > 0 || pickedQuotes.has(summary.id)
    if (!touches || summary.gross <= 0) return []

    const endTotal = summary.freeBilled + added + summary.planTotal
    const excess = endTotal - summary.gross
    if (excess <= 1 || summary.freeBilled + added <= 0) return []

    return [{
      id: summary.id,
      number: summary.number ?? '',
      billed: summary.alreadyBilled > 0 ? summary.alreadyBilled : summary.planTotal,
      plannedOnly: summary.alreadyBilled === 0,
      excess,
    }]
  })
})

// A quote's lines bring their unit along, but a typed number never changes its own.
const lineModes = computed(() => draft.value.rows
  .map((row) => projectLines.value.find((line) => (line.id ? row.quoteItemId === line.id : row.timeQuoteId === line.timeQuoteId))?.pricesIncludeVat)
  .filter((mode) => mode !== undefined))
const wantedMode = computed(() => lineModes.value[0] ?? props.studioSettings.pricesIncludeVat)
const isAmount = (discount: string) => discount !== '' && !discount.includes('%')
const hasTyped = computed(() => isAmount(draft.value.discount) || draft.value.rows.some((row) =>
  !row.installmentId && !row.quoteItemId && !row.timeQuoteId && (String(row.unitPrice) !== '' || isAmount(row.discount))))
const priceModeConflict = computed(() => hasTyped.value && wantedMode.value !== draft.value.pricesIncludeVat)

// Also on leaving a field, not on every keystroke: a price cleared to be retyped keeps its unit.
function followWantedMode() {
  const included = wantedMode.value
  if (hasTyped.value || draft.value.pricesIncludeVat === included) return

  draft.value.pricesIncludeVat = included
  draft.value.rows = draft.value.rows.map((row) => {
    const rate = projectRates.value.find((candidate) => candidate.id === row.installmentId)

    return rate ? { ...row, unitPrice: centsToEuros(included ? rate.amount : rate.net) } : row
  })
}

watch([wantedMode, () => draft.value.rows.length], followWantedMode)

function takeLines(lines: QuoteLine[]) {
  draft.value.rows = [...draft.value.rows, ...lines.map((line) => ({
    title: line.title,
    description: line.description ?? '',
    quantity: line.quantity,
    unitPrice: centsToEuros(line.unitPrice),
    discount: formatDiscount(line.discountType ?? null, line.discountValue ?? null),
    taxCategory: line.taxCategory,
    selectable: false,
    selected: false,
    outcome: '',
    hasImage: false,
    quoteItemId: line.id ?? undefined,
    timeQuoteId: line.timeQuoteId ?? undefined,
  }))]
}

// The row shows the rate's net at the studio's rate; the server bills the gross itself.
function pick(rate: Rate) {
  draft.value.rows = [...draft.value.rows, {
    title: rate.label,
    description: '',
    quantity: 1,
    unitPrice: centsToEuros(draft.value.pricesIncludeVat ? rate.amount : rate.net),
    discount: '',
    taxCategory: 'standard',
    selectable: false,
    selected: false,
    outcome: '',
    hasImage: false,
    installmentId: rate.id,
  }]
}

const payload = computed(() => {
  const quote = buildQuotePayload(draft.value, { canManageCatalog: false })

  return {
    contact_id: contact.value?.id,
    contact: newContact.value ?? undefined,
    case_id: project.value?.id,
    // Without a typed number there is no unit to keep: the lines' or the studio's applies.
    prices_include_vat: hasTyped.value ? quote.prices_include_vat : wantedMode.value,
    issued_on: issuedOn.value || null,
    service_on: serviceOn.value || null,
    due_on: dueOn.value || null,
    discount_type: quote.discount_type,
    discount_value: quote.discount_value,
    items: quote.items.map((item, index) => ({ ...item, tax_category: draft.value.rows[index].installmentId ? undefined : item.tax_category, installment_id: draft.value.rows[index].installmentId, quote_item_id: draft.value.rows[index].quoteItemId, time_quote_id: draft.value.rows[index].timeQuoteId })),
    ...texts.value,
  }
})

const { t } = useI18n()
const form = useForm({})
const clientErrors = ref<Record<string, string>>({})
const errors = computed<Record<string, string | undefined>>(() => ({
  ...(form.errors as Record<string, string | undefined>),
  ...clientErrors.value,
  ...(priceModeConflict.value ? { prices_include_vat: t('invoicesCreate.priceModesMixed') } : {}),
}))
const lineError = computed(() =>
  errors.value.discount
  ?? Object.entries(errors.value).find(([key]) => key.startsWith('items.'))?.[1],
)
const hasFreeRows = computed(() => draft.value.rows.some((row) => !row.installmentId))

// Issuing deletes this draft, and its audit event makes this tab reload its
// own URL while the POST is still on its way to the send page: a 404 (AURIC-78).
const stopLive = router.on('live', (event) => {
  if (form.processing) event.preventDefault()
})
onUnmounted(stopLive)

function validate(): boolean {
  clientErrors.value = validateQuoteDraft(draft.value, { amount: t('common.invalid.amount'), discount: t('common.invalid.discount') })

  return !priceModeConflict.value && Object.keys(clientErrors.value).length === 0
}

function submit() {
  if (!validate()) return

  form.transform(() => ({ ...payload.value, draft_id: props.draft?.id })).post('/rechnungen')
}

function saveDraft() {
  if (!validate()) return

  const request = form.transform(() => payload.value)

  if (props.draft) request.put(`/rechnungen/entwuerfe/${props.draft.id}`)
  else request.post('/rechnungen/entwuerfe')
}

</script>

<template>
  <AdminLayout active="rechnungen">
    <FormShell :title="$t(props.draft ? 'invoicesCreate.draftTitle' : 'invoicesCreate.title')" wide>
      <template #head>
        <ChoiceGroup
          class="ml-auto"
          :model-value="previewing ? 'preview' : 'edit'"
          :options="[{ value: 'edit', label: $t('common.edit') }, { value: 'preview', label: $t('common.preview') }]"
          @update:model-value="(value) => (previewing = value === 'preview')"
        />
        <Button type="button" variant="outline" :disabled="form.processing" @click="saveDraft">
          {{ $t('invoicesCreate.saveDraft') }}
        </Button>
        <Button
          type="submit"
          form="invoice"
          :disabled="!draft.rows.length || (!contact && !newContact && !project) || !!recipientBlock || form.processing"
          :aria-describedby="recipientBlock ? 'invoice-recipient-block' : undefined"
        >
          {{ $t('invoicesCreate.submit') }}
        </Button>
      </template>

      <InvoicePreviewPane v-if="previewing" class="mx-auto max-w-[900px]" :payload="payload" />

      <DocumentPaper v-show="!previewing" :studio="studioSettings.displayName ?? ''" :kind="$t('invoicesCreate.paperKind')" :date="dayWithWeekday(issuedOn || null)">
        <form id="invoice" class="grid content-start gap-4" @submit.prevent="submit" @focusout="followWantedMode">
          <div class="grid grid-cols-[minmax(0,1fr)_260px] items-start gap-8 max-[640px]:grid-cols-1 max-[640px]:gap-4">
            <Field :label="$t('invoicesCreate.recipient')" :error="errors['contact.name'] ?? errors.contact_id">
              <div v-if="newContact" class="grid grid-cols-2 gap-2">
                <Input :aria-label="$t('invoicesCreate.name')" v-model="newContact.name" :placeholder="$t('invoicesCreate.name')" required />
                <Input :aria-label="$t('invoicesCreate.email')" v-model="newContact.email" type="email" :placeholder="$t('invoicesCreate.email')" />
                <Input :aria-label="$t('invoicesCreate.street')" v-model="newContact.street" class="col-span-2" :placeholder="$t('invoicesCreate.street')" />
                <Input :aria-label="$t('invoicesCreate.postcode')" v-model="newContact.postcode" :placeholder="$t('invoicesCreate.postcode')" />
                <Input :aria-label="$t('invoicesCreate.city')" v-model="newContact.city" :placeholder="$t('invoicesCreate.city')" />
                <Button class="col-span-2 justify-self-start" type="button" variant="secondary" @click="newContact = null">
                  {{ $t('common.edit') }}
                </Button>
              </div>
              <InvoiceTargetTypeahead
                v-else
                v-model:project="project"
                v-model:contact="contact"
                :rates="rates"
                :billable="billable"
                @create-new="(term) => (newContact = { name: term, email: '', street: '', postcode: '', city: '' })"
              />
              <p v-if="recipientBlock && project" id="invoice-recipient-block" role="alert" class="m-0 text-small text-destructive">
                {{ $t(recipientBlock) }} ·
                <Link class="text-ring underline" :href="`/auftraege/${project.id}#kunde`">{{ $t('payments.issuePickPrimary') }}</Link>
              </p>
            </Field>

            <div class="grid gap-2">
              <Field v-slot="{ id }" :label="$t('payments.invoiceDate')" :error="errors.issued_on">
                <DatePicker :id="id" v-model="issuedOn" required />
              </Field>
              <Field v-slot="{ id }" :label="$t('payments.serviceOn')" :error="errors.service_on">
                <DatePicker :id="id" v-model="shownServiceOn" />
              </Field>
              <template v-if="hasFreeRows || billsLateRate || !draft.rows.length">
                <Field v-slot="{ id }" :label="$t('payments.dueOn')" :error="errors.due_on">
                  <DatePicker :id="id" v-model="dueOn" required />
                </Field>
                <ChoiceGroup v-model="term" :options="TERMS.map((days) => ({ value: String(days), label: $t('invoicesCreate.termDays', { days }) }))" />
              </template>
            </div>
          </div>

          <Field v-if="openRates.length" :label="$t('invoicesCreate.rates')">
            <div class="flex flex-wrap gap-2">
              <Button v-for="rate in openRates" :key="rate.id" variant="outline" type="button" @click="pick(rate)">
                + {{ rate.label }} · {{ formatEuros(rate.amount) }}
              </Button>
            </div>
          </Field>
          <p v-if="billsUnclearRate" class="m-0 text-small text-muted-foreground">{{ $t('payments.issueUnclearQuote') }}</p>

          <div v-if="quoteOffers.length" class="grid justify-items-start gap-4">
            <div v-for="offer in quoteOffers" :key="offer.id" class="grid justify-items-start gap-2">
              <Button v-if="offer.open.length" variant="outline" type="button" @click="takeLines(offer.open)">
                {{ $t('invoicesCreate.fromOffer', { number: offer.number, amount: formatEuros(offer.gross) }) }}
              </Button>
              <p v-if="offer.notice" class="m-0 text-small text-muted-foreground">{{ $t(`invoicesCreate.${offer.notice}`) }}</p>
              <p v-if="offer.gap" class="m-0 text-small text-muted-foreground">
                {{ $t('invoicesCreate.quoteGap', { quote: formatEuros(offer.gap.quote), invoice: formatEuros(offer.gap.invoice) }) }}
              </p>
            </div>
          </div>
          <div v-else-if="openLines.length || quoteNotice || quoteGap" class="grid justify-items-start gap-2">
            <Button v-if="openLines.length" variant="outline" type="button" @click="takeLines(openLines)">
              {{ $t('invoicesCreate.fromQuote', openLines.length) }}
            </Button>
            <p v-if="quoteNotice" class="m-0 text-small text-muted-foreground">{{ $t(`invoicesCreate.${quoteNotice}`) }}</p>
            <p v-if="quoteGap" class="m-0 text-small text-muted-foreground">
              {{ $t('invoicesCreate.quoteGap', { quote: formatEuros(quoteGap.quote), invoice: formatEuros(quoteGap.invoice) }) }}
            </p>
          </div>

          <Alert
            v-for="warning in doubleBillingWarnings"
            :key="warning.id"
            role="status"
            class="border-0 bg-[var(--due-bg)] px-4 py-4"
          >
            <AlertDescription class="text-small text-foreground [overflow-wrap:anywhere]">
              {{ $t(warning.plannedOnly ? 'payments.doubleBillingPlanned' : 'payments.doubleBilling', { number: warning.number, billed: formatEuros(warning.billed), excess: formatEuros(warning.excess) }) }}
            </AlertDescription>
          </Alert>

          <Field :label="$t('quotes.intro')">
            <LetterField v-model="texts.intro" bare />
          </Field>

          <Field :label="$t('quotes.items')" :error="errors.items ?? errors.prices_include_vat ?? lineError">
            <QuotePositionsCard
              v-model="draft"
              mode="classic"
              quote-id=""
              :can-manage-catalog="false"
              :packages="packages"
              :catalog-items="catalogItems"
              :vat-settings="vatSettings"
              :service-on="shownServiceOn"
              :invoice-payload="payload"
              :errors="errors"
            >
              <Field :label="$t('quotes.outro')">
                <LetterField v-model="texts.outro" />
              </Field>
            </QuotePositionsCard>
          </Field>

          <p v-if="errors.invoice" class="text-small text-destructive">{{ errors.invoice }}</p>
        </form>
      </DocumentPaper>
    </FormShell>

    <InvoiceDataGate
      :open="gateOpen"
      :first="firstInvoice"
      :missing="missingInvoiceData"
      :settings="studioSettings"
      @done="gateOpen = false"
      @cancel="router.visit('/rechnungen')"
    />
  </AdminLayout>
</template>
