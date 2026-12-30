<script setup lang="ts">
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import DocumentPaper from '@/admin/components/document/DocumentPaper.vue'
import InvoicePreviewPane from '@/admin/components/payments/InvoicePreviewPane.vue'
import LetterField from '@/admin/components/quote/LetterField.vue'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { ChoiceGroup } from '@/ui/choice-group'
import { DatePicker } from '@/ui/date-picker'
import { Field } from '@/ui/field'
import { Textarea } from '@/ui/textarea'
import { formatEuros } from '@/lib/money'
import { dayWithWeekday, isoDate, shortDate } from '@/admin/lib/dates'

type Draft = { taken?: boolean[]; item_ids?: number[]; issued_on?: string | null; reason?: string | null; intro?: string | null; outro?: string | null; send?: boolean }

const props = defineProps<{
  invoice: App.Payments.Data.InvoiceDetailData
  creditable: number
  stripeRefundable?: number
  creditedItemIds?: number[]
  pendingItemIds?: number[] | null
  unallocatedCreditAmount?: number
  draft: Draft | null
  studioName: string | null
  refundToken?: string
}>()

const row = computed(() => props.invoice.row)
const creditedSet = computed(() => new Set(props.creditedItemIds ?? []))
const isCredited = (itemId: number) => creditedSet.value.has(itemId)
const selectable = computed(() => props.invoice.items.length > 1)
const taken = ref(
  props.invoice.items.map((item, index) => {
    if (creditedSet.value.has(item.id)) return false
    if (props.invoice.items.length === 1) return true
    if (props.pendingItemIds && props.pendingItemIds.length > 0) return props.pendingItemIds.includes(item.id)
    if (props.draft?.item_ids && props.draft.item_ids.length > 0) return props.draft.item_ids.includes(item.id)
    return props.draft?.taken?.[index] ?? true
  }),
)
const selectedItemIds = computed(() =>
  props.invoice.items
    .filter((item, index) => !creditedSet.value.has(item.id) && (!selectable.value || taken.value[index]))
    .map((item) => item.id),
)
const amount = computed(() =>
  props.invoice.items.reduce(
    (sum, item, index) => sum + (!creditedSet.value.has(item.id) && (!selectable.value || taken.value[index]) ? item.gross : 0),
    0,
  ),
)
const over = computed(() => amount.value > props.creditable)
const cannotSubmit = computed(() => form.processing || selectedItemIds.value.length === 0 || amount.value <= 0 || over.value)
const previewing = ref(false)
const confirmingSkipStripe = ref(false)
const form = useForm({
  issued_on: props.draft?.issued_on ?? isoDate(new Date()),
  reason: props.draft?.reason ?? '',
  intro: props.draft?.intro ?? '',
  outro: props.draft?.outro ?? '',
  send: props.draft?.send ?? true,
  without_stripe_refund: false,
})
const stripeRefundAmount = computed(() =>
  props.invoice.hasStripePayment && !form.without_stripe_refund && props.stripeRefundable !== undefined && amount.value > 0 && props.stripeRefundable < amount.value
    ? props.stripeRefundable
    : null,
)
const payload = computed(() => ({
  item_ids: selectedItemIds.value,
  amount: amount.value,
  issued_on: form.issued_on || null,
  reason: form.reason,
  intro: form.intro,
  outro: form.outro,
}))

const errors = computed(() => form.errors as Record<string, string | undefined>)

function doSubmit() {
  confirmingSkipStripe.value = false
  form.transform((data) => ({
    ...data,
    ...payload.value,
    ...(props.refundToken ? { refund_token: props.refundToken } : {}),
  })).post(`/rechnungen/${row.value.id}/gutschrift`)
}

function submit() {
  if (props.invoice.hasStripePayment && form.without_stripe_refund) {
    confirmingSkipStripe.value = true
    return
  }
  doSubmit()
}

function saveDraft() {
  form.transform((data) => ({ ...data, issued_on: data.issued_on || null, taken: taken.value, item_ids: selectedItemIds.value })).put(`/rechnungen/${row.value.id}/gutschrift/entwurf`)
}
</script>

<template>
  <AdminLayout active="rechnungen">
    <FormShell :title="$t(props.draft ? 'creditNoteBuilder.draftTitle' : 'creditNoteBuilder.title', { number: row.number })" :kicker="$t('invoiceDetail.title', { number: row.number })" :kicker-href="`/rechnungen/${row.id}`" wide>
      <template #head>
        <ChoiceGroup
          class="ml-auto"
          :model-value="previewing ? 'preview' : 'edit'"
          :options="[{ value: 'edit', label: $t('common.edit') }, { value: 'preview', label: $t('common.preview') }]"
          @update:model-value="(value) => (previewing = value === 'preview')"
        />
        <Button type="button" variant="outline" :disabled="form.processing" @click="saveDraft">{{ $t('invoicesCreate.saveDraft') }}</Button>
        <Button type="submit" form="credit-note" :disabled="cannotSubmit">{{ $t('creditNoteBuilder.submit') }}</Button>
      </template>

      <Alert v-if="invoice.stripeRefundReviewNeeded" variant="warning" class="mb-4">
        <AlertTitle>{{ $t('invoiceDetail.stripeRefundReviewTitle') }}</AlertTitle>
        <AlertDescription>{{ $t('invoiceDetail.stripeRefundReviewBody') }}</AlertDescription>
      </Alert>

      <Alert v-if="(unallocatedCreditAmount ?? 0) > 0" variant="warning" class="mb-4">
        <AlertTitle>{{ $t('creditNoteBuilder.unallocatedCreditTitle') }}</AlertTitle>
        <AlertDescription>{{ $t('creditNoteBuilder.unallocatedCreditBody', { amount: formatEuros(unallocatedCreditAmount ?? 0) }) }}</AlertDescription>
      </Alert>

      <InvoicePreviewPane v-if="previewing" class="mx-auto max-w-[900px]" :payload="payload" :url="`/rechnungen/${row.id}/gutschrift/vorschau`" :portal="false" />

      <DocumentPaper v-show="!previewing" :studio="studioName ?? ''" :kind="$t('creditNoteBuilder.kind')" :date="dayWithWeekday(form.issued_on || null)">
        <form id="credit-note" class="grid content-start gap-4" @submit.prevent="submit">
          <div class="grid grid-cols-[minmax(0,1fr)_260px] items-start gap-8 max-[640px]:grid-cols-1 max-[640px]:gap-4">
            <div>
              <div class="text-small text-ink-2">{{ $t('invoiceDetail.recipient') }}</div>
              <div class="font-semibold">{{ invoice.recipient ?? '[gelöscht]' }}</div>
              <div class="text-small text-ink-2">{{ $t('creditNoteBuilder.reference', { number: row.number, date: shortDate(`${row.issuedOn}T12:00`) }) }}</div>
            </div>

            <Field v-slot="{ id }" :label="$t('creditNoteBuilder.date')" :error="form.errors.issued_on">
              <DatePicker :id="id" v-model="form.issued_on" required />
            </Field>
          </div>

          <Field :label="$t('quotes.intro')">
            <LetterField v-model="form.intro" bare />
          </Field>

          <table class="w-full border-collapse text-left">
            <thead>
              <tr class="border-b border-foreground text-small text-ink-2">
                <th v-if="selectable" class="w-10 pb-2" />
                <th class="pb-2 font-semibold">{{ $t('invoiceDetail.description') }}</th>
                <th class="pb-2 text-right font-semibold">{{ $t('invoiceDetail.quantity') }}</th>
                <th class="pb-2 text-right font-semibold">{{ $t('creditNoteBuilder.gross') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(item, index) in invoice.items" :key="item.id ?? index" class="border-b border-border align-top" :class="!isCredited(item.id) && (!selectable || taken[index]) ? '' : 'text-ink-2'">
                <td v-if="selectable" class="py-2"><Checkbox v-model="taken[index]" :disabled="isCredited(item.id)" :aria-label="item.title" /></td>
                <td class="py-2">
                  {{ item.title }}
                  <span v-if="item.description" class="block text-small text-ink-2">{{ item.description }}</span>
                  <span v-if="isCredited(item.id)" class="block text-small text-ink-2">{{ $t('creditNoteBuilder.alreadyCredited') }}</span>
                </td>
                <td class="py-2 text-right tabular-nums">{{ item.quantity }}</td>
                <td class="py-2 text-right font-semibold tabular-nums">−{{ formatEuros(item.gross) }}</td>
              </tr>
            </tbody>
          </table>
          <p class="m-0 text-small text-ink-2">{{ $t('creditNoteBuilder.wholePositionsOnly') }}</p>

          <div class="flex items-start gap-8 max-[640px]:flex-col max-[640px]:gap-4">
            <Field class="min-w-0 flex-1 max-[640px]:w-full" :label="$t('quotes.outro')">
              <LetterField v-model="form.outro" />
            </Field>
            <div class="grid w-[320px] max-w-full grid-cols-[1fr_auto] gap-x-6 border-t border-foreground pt-3 text-title font-semibold tabular-nums max-[640px]:w-full">
              <span>{{ $t('creditNoteBuilder.kind') }}</span>
              <span class="text-right">−{{ formatEuros(amount) }}</span>
            </div>
          </div>
          <p v-if="over" class="m-0 text-right text-small text-destructive">{{ $t('creditNoteBuilder.exceeds', { amount: formatEuros(creditable) }) }}</p>
          <p v-if="stripeRefundAmount !== null" class="m-0 text-right text-small text-ink-2 tabular-nums">{{ $t('creditNoteBuilder.stripeRefundCap', { amount: formatEuros(stripeRefundAmount) }) }}</p>

          <Field :label="$t('creditNoteBuilder.reason')" :error="errors.reason ?? errors.item_ids ?? errors.amount">
            <Textarea v-model="form.reason" rows="3" maxlength="1000" required />
          </Field>

          <label class="flex items-center gap-2">
            <Checkbox v-model="form.send" />
            {{ $t('creditNoteBuilder.send') }}
          </label>

          <label v-if="invoice.hasStripePayment" class="flex items-center gap-2">
            <Checkbox v-model="form.without_stripe_refund" />
            {{ $t('creditNoteBuilder.withoutStripeRefund') }}
          </label>

          <Alert v-if="invoice.hasStripePayment && form.without_stripe_refund" variant="warning">
            <AlertDescription>{{ $t('creditNoteBuilder.withoutStripeRefundWarning') }}</AlertDescription>
          </Alert>
        </form>
      </DocumentPaper>
    </FormShell>

    <AlertDialog v-model:open="confirmingSkipStripe">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('creditNoteBuilder.withoutStripeRefundConfirmTitle') }}</AlertDialogTitle>
          <AlertDialogDescription>{{ $t('creditNoteBuilder.withoutStripeRefundWarning') }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction @click="doSubmit">{{ $t('creditNoteBuilder.withoutStripeRefundConfirmAction') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </AdminLayout>
</template>
