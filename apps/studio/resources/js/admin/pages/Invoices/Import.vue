<script setup lang="ts">
import { useQuoteCalculation } from '@/admin/lib/useQuoteFigures'
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import InvoiceTargetTypeahead from '@/admin/components/payments/InvoiceTargetTypeahead.vue'
import QuotePositionsCard from '@/admin/components/quote/QuotePositionsCard.vue'
import { buildQuotePayload, calculationPayload, rowsFromInvoiceItems, validateQuoteDraft, type InvoiceItemPayload, type QuoteDraft } from '@/admin/components/quote/quotePayload'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import { DatePicker } from '@/ui/date-picker'
import { DropArea } from '@/ui/drop-area'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { centsToEuros, eurosToCents, formatDiscount, formatPercent } from '@/lib/money'
import { MAX_FILE_BYTES } from '@/admin/lib/legacyDocument'
import { importPayload, RATES, type PaidState } from '@/admin/lib/invoiceImport'

type Stored = {
  id: string
  number: string
  issuedOn: string
  dueOn: string | null
  mode: 'total' | 'items'
  total: number
  rate: number
  vat: number
  vatEdited: boolean
  discountType: string | null
  discountValue: number | null
  items: InvoiceItemPayload[]
  payments: { amount: number; paidOn: string }[]
  fileName: string | null
}

const props = defineProps<{
  invoice: Stored | null
  project: App.Crm.Data.CaseSuggestionData | null
  contact: App.Crm.Data.ContactSuggestionData | null
}>()

const { t } = useI18n()

const stored = props.invoice
const project = ref(props.project)
const contact = ref(props.contact)
const newContact = ref<{ name: string; email: string; street: string; postcode: string; city: string } | null>(null)

const number = ref(stored?.number ?? '')
const issuedOn = ref(stored?.issuedOn ?? '')
const dueOn = ref(stored?.dueOn ?? '')
const mode = ref<'total' | 'items'>(stored?.mode ?? 'total')
const rate = ref(String(stored?.rate ?? 1900))
const gross = ref(stored && stored.mode === 'total' ? centsToEuros(stored.total) : '')
const vat = ref(stored && stored.mode === 'total' ? centsToEuros(stored.vat) : '')
const total = ref(stored && stored.mode === 'items' ? centsToEuros(stored.total) : '')
const totalTouched = ref(stored?.mode === 'items')
const paid = ref<PaidState>(stored ? (stored.payments.length === 0 ? 'open' : stored.payments.length === 1 && stored.payments[0].amount === stored.total ? 'paid' : 'partial') : 'paid')
const paidOn = ref(stored?.payments.length === 1 ? stored.payments[0].paidOn : '')
const payments = ref(stored && paid.value === 'partial' ? stored.payments.map((row) => ({ paidOn: row.paidOn, amount: centsToEuros(row.amount) })) : [{ paidOn: '', amount: '' }])

const draft = ref<QuoteDraft>({
  pricingMode: 'classic',
  validUntil: '',
  discount: formatDiscount(stored?.discountType ?? null, stored?.discountValue ?? null),
  discountHidden: false,
  intro: '',
  outro: '',
  rows: rowsFromInvoiceItems(stored?.mode === 'items' ? stored.items : []),
  slider: { hourlyRate: '', minHours: null, maxHours: null, imagesPerHour: null, hours: null, stages: [] },
  recipientContact: null,
  recipientStreet: null,
  recipientPostcode: null,
  recipientCity: null,
  timeTitle: null,
  timeDescription: null,
  timeSortOrder: 0,
})

const vatSettings = computed(() => ({ mode: 'standard', rate: Number(rate.value), note: null }))
const calculation = useQuoteCalculation(() => ({ ...calculationPayload(draft.value), paper_rate: vatSettings.value.rate, paper_gross: mode.value === 'total' ? eurosToCents(gross.value) || undefined : undefined }))
const computedGross = computed(() => calculation.value?.figures.gross)

// The VAT follows the gross until someone types into it.
const vatTouched = ref(stored?.mode === 'total' && stored.vatEdited)
watch(() => calculation.value?.grossVat, (value) => {
  if (value !== null && value !== undefined && !vatTouched.value) vat.value = centsToEuros(value)
})
watch(computedGross, (value) => {
  if (!totalTouched.value && value !== undefined) total.value = centsToEuros(value)
}, { immediate: !stored })

const file = ref<File | null>(null)
const picked = ref<string | null>(stored?.fileName ?? null)
const form = useForm<{ file: File | null }>({ file: null })
const errors = computed(() => form.errors as Record<string, string | undefined>)
const itemsError = computed(() => errors.value.items ?? errors.value.discount ?? Object.entries(errors.value).find(([key]) => key.startsWith('items.'))?.[1])

function pick([chosen]: File[]) {
  file.value = null
  picked.value = stored?.fileName ?? null
  form.clearErrors('file')

  if (chosen.size > MAX_FILE_BYTES) return form.setError('file', t('uploads.tooLarge'))

  file.value = chosen
  picked.value = chosen.name
}

const body = computed(() => {
  const built = buildQuotePayload(draft.value, { canManageCatalog: false })

  return {
    ...importPayload({
      number: number.value,
      issuedOn: issuedOn.value,
      dueOn: dueOn.value,
      mode: mode.value,
      gross: gross.value,
      rate: Number(rate.value),
      vat: vat.value,
    vatEdited: vatTouched.value,
      items: built.items.map((item, index) => ({ ...item, tax_category: undefined, vat_rate: draft.value.rows[index].vatRate ?? null })),
      discount: { type: built.discount_type, value: built.discount_value },
      total: total.value,
      paid: paid.value,
      paidOn: paidOn.value,
      payments: payments.value,
    }),
    contact_id: contact.value?.id,
    contact: newContact.value ?? undefined,
    case_id: project.value?.id,
  }
})

const ready = computed(() => number.value !== '' && issuedOn.value !== '' && (contact.value || newContact.value || project.value) && (stored || file.value))

function submit() {
  form.clearErrors()
  let invalid = false

  if (mode.value === 'total') {
    const grossCents = eurosToCents(gross.value)
    if (grossCents === null || Number.isNaN(grossCents)) {
      form.setError('total' as never, t('common.invalid.amount'))
      invalid = true
    }

    const vatCents = eurosToCents(vat.value)
    if (vatCents !== null && Number.isNaN(vatCents)) {
      form.setError('tax_lines' as never, t('common.invalid.amount'))
      invalid = true
    }
  } else {
    const draftErrors = validateQuoteDraft(draft.value, { amount: t('common.invalid.amount'), discount: t('common.invalid.discount') })
    for (const [key, message] of Object.entries(draftErrors)) {
      form.setError(key as never, message)
      invalid = true
    }

    const totalCents = eurosToCents(total.value)
    if (totalCents === null || Number.isNaN(totalCents)) {
      form.setError('total' as never, t('common.invalid.amount'))
      invalid = true
    }
  }

  if (paid.value === 'partial') {
    payments.value.forEach((row, index) => {
      const amount = eurosToCents(row.amount)
      if (amount === null || Number.isNaN(amount)) {
        form.setError(`payments.${index}.amount` as never, t('common.invalid.amount'))
        invalid = true
      }
    })
  }

  if (invalid) return

  form
    .transform(() => ({ ...body.value, file: file.value, ...(stored ? { _method: 'put' } : {}) }))
    .post(stored ? `/rechnungen/${stored.id}/hochgeladen` : '/rechnungen/hochladen', { forceFormData: true, preserveScroll: true })
}
</script>

<template>
  <AdminLayout active="rechnungen">
    <FormShell :title="stored ? $t('invoiceImport.editTitle', { number: stored.number }) : $t('invoiceImport.title')">
      <template #head>
        <Button class="ml-auto" type="submit" form="invoice-import" :disabled="!ready || form.processing" :state="form.processing ? 'loading' : 'idle'">
          {{ $t(stored ? 'common.save' : 'uploads.submit') }}
        </Button>
      </template>

      <form id="invoice-import" class="grid content-start gap-8" @submit.prevent="submit">
        <Field class="min-w-0" :label="$t('uploads.file')" :error="errors.file">
          <DropArea class="min-w-0" accept=".pdf,.jpg,.jpeg,.png" @files="pick">
            <span class="min-w-0 truncate text-body">{{ picked ?? $t('common.drop') }}</span>
          </DropArea>
        </Field>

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
            :rates="{}"
            :billable="[]"
            @create-new="(term) => (newContact = { name: term, email: '', street: '', postcode: '', city: '' })"
          />
        </Field>

        <div class="grid grid-cols-3 gap-4 max-[640px]:grid-cols-1">
          <Field v-slot="{ id }" :label="$t('invoiceImport.number')" :error="errors.number">
            <Input :id="id" v-model="number" type="text" maxlength="64" required />
          </Field>
          <Field v-slot="{ id }" :label="$t('payments.invoiceDate')" :error="errors.issued_on">
            <DatePicker :id="id" v-model="issuedOn" required />
          </Field>
          <Field v-slot="{ id }" :label="$t('payments.dueOn')" :error="errors.due_on">
            <DatePicker :id="id" v-model="dueOn" />
          </Field>
        </div>

        <div class="grid content-start gap-4">
          <ChoiceGroup
            v-model="mode"
            :options="[{ value: 'total', label: $t('invoiceImport.total') }, { value: 'items', label: $t('invoiceImport.items') }]"
          />

          <div v-if="mode === 'total'" class="grid grid-cols-3 gap-4 max-[640px]:grid-cols-1">
            <Field v-slot="{ id }" :label="$t('invoiceImport.gross')" :error="errors.total">
              <InputGroup>
                <InputGroupInput :id="id" v-model="gross" class="tabular-nums" type="text" inputmode="decimal" required />
                <InputGroupAddon align="inline-end">€</InputGroupAddon>
              </InputGroup>
            </Field>
            <Field v-slot="{ id }" :label="$t('invoiceImport.rate')" :error="errors.vat_rate">
              <Select v-model="rate">
                <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="option in RATES" :key="option" :value="String(option)">{{ option === 0 ? $t('invoiceImport.noVat') : `${formatPercent(option)} %` }}</SelectItem>
                </SelectContent>
              </Select>
            </Field>
            <Field v-slot="{ id }" :label="$t('invoiceImport.vat')" :error="errors.tax_lines">
              <InputGroup>
                <InputGroupInput :id="id" v-model="vat" class="tabular-nums" type="text" inputmode="decimal" @input="vatTouched = true" />
                <InputGroupAddon align="inline-end">€</InputGroupAddon>
              </InputGroup>
            </Field>
          </div>

          <template v-else>
            <Field v-slot="{ id }" class="max-w-60" :label="$t('invoiceImport.rate')" :error="errors.vat_rate">
              <Select v-model="rate">
                <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="option in RATES" :key="option" :value="String(option)">{{ option === 0 ? $t('invoiceImport.noVat') : `${formatPercent(option)} %` }}</SelectItem>
                </SelectContent>
              </Select>
            </Field>
            <Field :label="$t('invoiceImport.items')" :error="itemsError">
              <QuotePositionsCard v-model="draft" invoice import-rates mode="classic" quote-id="" :can-manage-catalog="false" :packages="[]" :catalog-items="[]" :vat-settings="vatSettings" :errors="errors" />
            </Field>
            <Field v-slot="{ id }" class="max-w-60" :label="$t('invoiceImport.totalOnInvoice')" :error="errors.total">
              <InputGroup>
                <InputGroupInput :id="id" v-model="total" class="tabular-nums" type="text" inputmode="decimal" required @input="totalTouched = true" />
                <InputGroupAddon align="inline-end">€</InputGroupAddon>
              </InputGroup>
            </Field>
          </template>
        </div>

        <div class="grid content-start gap-4">
          <ChoiceGroup
            v-model="paid"
            :options="[{ value: 'paid', label: $t('invoiceImport.paid') }, { value: 'partial', label: $t('invoiceImport.partial') }, { value: 'open', label: $t('invoiceImport.open') }]"
          />

          <Field v-if="paid === 'paid'" v-slot="{ id }" class="max-w-60" :label="$t('payments.markPaidDate')" :error="errors.paid_on">
            <DatePicker :id="id" v-model="paidOn" required />
          </Field>

          <template v-if="paid === 'partial'">
            <div v-for="(row, index) in payments" :key="index" class="grid grid-cols-[1fr_1fr_auto] items-end gap-4 max-[640px]:grid-cols-2">
              <Field v-slot="{ id }" :label="$t('payments.markPaidDate')" :error="errors[`payments.${index}.paid_on`]">
                <DatePicker :id="id" v-model="row.paidOn" required />
              </Field>
              <Field v-slot="{ id }" :label="$t('uploads.amount')" :error="errors[`payments.${index}.amount`] ?? (index === 0 ? errors.payments : undefined)">
                <InputGroup>
                  <InputGroupInput :id="id" v-model="row.amount" class="tabular-nums" type="text" inputmode="decimal" required />
                  <InputGroupAddon align="inline-end">€</InputGroupAddon>
                </InputGroup>
              </Field>
              <Button v-if="payments.length > 1" class="max-[640px]:col-span-2 max-[640px]:justify-self-start" variant="ghost" type="button" @click="payments.splice(index, 1)">{{ $t('common.remove') }}</Button>
            </div>
            <Button class="justify-self-start" variant="outline" type="button" @click="payments.push({ paidOn: '', amount: '' })">{{ $t('invoiceImport.addPayment') }}</Button>
          </template>
        </div>

        <p v-if="errors.invoice" class="text-small text-destructive">{{ errors.invoice }}</p>
      </form>
    </FormShell>
  </AdminLayout>
</template>
