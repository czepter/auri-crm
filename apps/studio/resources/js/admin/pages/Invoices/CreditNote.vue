<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useDebounceFn } from '@vueuse/core'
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
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Textarea } from '@/ui/textarea'
import { centsToEuros, eurosToCents, formatEuros } from '@/lib/money'
import { dayWithWeekday, isoDate, shortDate } from '@/admin/lib/dates'

type Draft = { taken?: boolean[]; positions?: number[]; credit_full_remainder?: boolean; credit_free_only?: boolean; refund_amount?: number | null; issued_on?: string | null; reason?: string | null; intro?: string | null; outro?: string | null; send?: boolean }
type DraftState = {
  creditFreeOnly: boolean
  refundAmount: number
  creditFullRemainder: boolean
  positions?: number[] | null
  amount: number
  effectiveRefundAmount?: number
  over?: boolean
  stripeRefundAmount?: number | null
}

const props = defineProps<{
  invoice: App.Payments.Data.InvoiceDetailData
  creditable: number
  isOrderCancelled?: boolean
  unpaidPartialAmount?: number
  unpaidFreeAmount?: number
  unpaidFreePositions?: number[] | null
  stripeRefundable?: number
  creditedPositions?: number[]
  pendingPositions?: number[] | null
  unallocatedCreditAmount?: number
  canCreditFullRemainder?: boolean
  remainderOnly?: boolean
  ownCreditBlockedMessage?: string | null
  draft: Draft | null
  draftState?: DraftState
  studioName: string | null
  refundToken?: string
}>()

const row = computed(() => props.invoice.row)
const cancelledMode = computed(() => Boolean(props.isOrderCancelled))
const unpaidPartial = computed(() => cancelledMode.value ? (props.unpaidPartialAmount ?? 0) : 0)
const unpaidFree = computed(() => (cancelledMode.value && unpaidPartial.value === 0 ? (props.unpaidFreeAmount ?? 0) : 0))
const serverState = ref<DraftState>(
  props.draftState
    ? { ...props.draftState }
    : {
        creditFreeOnly: unpaidFree.value > 0 ? (props.draft?.credit_free_only ?? true) : false,
        refundAmount: props.draft?.credit_free_only && (props.draft?.refund_amount ?? 0) === 0
          ? props.creditable
          : (props.draft?.refund_amount ?? props.creditable),
        creditFullRemainder: Boolean(props.remainderOnly || props.draft?.credit_full_remainder),
        positions: props.pendingPositions ?? props.draft?.positions ?? null,
        amount: props.creditable,
        effectiveRefundAmount: props.creditable,
        over: false,
        stripeRefundAmount: null,
      },
)
const creditFreeOnly = ref(serverState.value.creditFreeOnly)
const freeOnlyActive = computed(() => unpaidFree.value > 0 && (props.creditable <= 0 || creditFreeOnly.value))
const refundInput = ref(centsToEuros(serverState.value.refundAmount))
const refundCents = computed(() => {
  const parsed = eurosToCents(refundInput.value)
  return parsed === null || Number.isNaN(parsed) ? null : parsed
})
const creditedSet = computed(() => new Set(props.creditedPositions ?? []))
const positionOf = (item: App.Payments.Data.InvoiceDetailData['items'][number], index: number) => item.position ?? index + 1
const isCredited = (position: number) => creditedSet.value.has(position)
const selectable = computed(() => !cancelledMode.value && !props.remainderOnly && props.invoice.items.length > 1)
const creditFullRemainder = ref(serverState.value.creditFullRemainder)
const initialPositions = props.draftState?.positions !== undefined
  ? props.draftState.positions
  : (props.pendingPositions !== undefined && props.pendingPositions !== null
      ? props.pendingPositions
      : props.draft?.positions)
const taken = ref(
  props.invoice.items.map((item, index) => {
    const pos = positionOf(item, index)
    if (creditedSet.value.has(pos)) return false
    if (props.invoice.items.length === 1) return true
    if (initialPositions !== undefined && initialPositions !== null) return initialPositions.includes(pos)
    return props.draft?.taken?.[index] ?? true
  }),
)
const selectedPositions = computed(() =>
  props.invoice.items
    .map((item, index) => ({ pos: positionOf(item, index), index }))
    .filter(({ pos, index }) => !creditedSet.value.has(pos) && (!selectable.value || taken.value[index]))
    .map(({ pos }) => pos),
)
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

const userEdited = ref(false)
const calculating = ref(false)
let stateRequestId = 0

const refreshStateFromServer = useDebounceFn(async () => {
  const id = ++stateRequestId
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''
  const body: Record<string, unknown> = {
    credit_free_only: creditFreeOnly.value,
    credit_full_remainder: cancelledMode.value ? false : creditFullRemainder.value,
    without_stripe_refund: form.without_stripe_refund,
    ...(props.refundToken ? { refund_token: props.refundToken } : {}),
  }

  if (cancelledMode.value) {
    if (!freeOnlyActive.value && refundCents.value !== null) {
      body.refund_amount = refundCents.value
    }
  } else if (!creditFullRemainder.value) {
    body.positions = selectedPositions.value
  }

  try {
    const response = await fetch(`/rechnungen/${row.value.id}/gutschrift/berechnen`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
      body: JSON.stringify(body),
    })

    if (id !== stateRequestId) return
    if (response.ok) {
      serverState.value = await response.json()
    }
  } catch {
    // Keep last verified server state on transient error.
  } finally {
    if (id === stateRequestId) calculating.value = false
  }
}, 120)

watch([creditFreeOnly, creditFullRemainder, refundInput, taken, () => form.without_stripe_refund], () => {
  userEdited.value = true
  calculating.value = true
  refreshStateFromServer()
}, { deep: true })

const amount = computed(() => serverState.value.amount)
const effectiveRefundAmount = computed(() =>
  serverState.value.effectiveRefundAmount ?? (freeOnlyActive.value ? 0 : serverState.value.amount),
)
const over = computed(() => Boolean(serverState.value.over))
const invalidCancelledRefund = computed(() =>
  cancelledMode.value && !freeOnlyActive.value && (refundCents.value === null || refundCents.value < (unpaidPartial.value > 0 ? 0 : 1)),
)
const cannotSubmit = computed(() =>
  form.processing
  || calculating.value
  || Boolean(props.ownCreditBlockedMessage)
  || invalidCancelledRefund.value
  || (!cancelledMode.value && Boolean(props.remainderOnly) && !props.canCreditFullRemainder)
  || (!cancelledMode.value && !creditFullRemainder.value && selectedPositions.value.length === 0)
  || amount.value <= 0
  || over.value,
)
const stripeRefundAmount = computed(() =>
  form.without_stripe_refund ? null : (serverState.value.stripeRefundAmount ?? null),
)
const omitUnverifiedPendingAmount = computed(() =>
  Boolean(props.pendingPositions?.length) && !userEdited.value && props.draftState?.positions === undefined,
)
const payload = computed(() => ({
  ...(freeOnlyActive.value
    ? {
        ...(props.unpaidFreePositions?.length ? { positions: props.unpaidFreePositions } : {}),
        refund_amount: 0,
      }
    : (cancelledMode.value
        ? { refund_amount: refundCents.value ?? 0 }
        : (creditFullRemainder.value ? {} : { positions: selectedPositions.value }))),
  ...(omitUnverifiedPendingAmount.value ? {} : { amount: amount.value }),
  issued_on: form.issued_on || null,
  reason: form.reason,
  intro: form.intro,
  outro: form.outro,
  ...(props.refundToken ? { refund_token: props.refundToken } : {}),
}))

const errors = computed(() => form.errors as Record<string, string | undefined>)

function doSubmit() {
  confirmingSkipStripe.value = false
  form.transform((data) => ({
    ...data,
    ...payload.value,
  })).post(`/rechnungen/${row.value.id}/gutschrift`)
}

function submit() {
  if (props.invoice.hasStripePayment && effectiveRefundAmount.value > 0 && form.without_stripe_refund) {
    confirmingSkipStripe.value = true
    return
  }
  doSubmit()
}

function saveDraft() {
  form.transform((data) => ({
    ...data,
    issued_on: data.issued_on || null,
    taken: taken.value,
    credit_full_remainder: cancelledMode.value ? false : creditFullRemainder.value,
    ...(cancelledMode.value
      ? (freeOnlyActive.value
          ? {
              credit_free_only: true,
              ...(props.unpaidFreePositions?.length ? { positions: props.unpaidFreePositions } : {}),
              refund_amount: null,
            }
          : {
              credit_free_only: false,
              refund_amount: refundCents.value ?? 0,
            })
      : (creditFullRemainder.value ? {} : { positions: selectedPositions.value })),
  })).put(`/rechnungen/${row.value.id}/gutschrift/entwurf`)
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

      <Alert v-if="ownCreditBlockedMessage" variant="warning" class="mb-4">
        <AlertDescription>{{ ownCreditBlockedMessage }}</AlertDescription>
      </Alert>

      <Alert v-else-if="remainderOnly" variant="warning" class="mb-4">
        <AlertTitle>{{ $t('creditNoteBuilder.remainderOnlyTitle') }}</AlertTitle>
        <AlertDescription>
          {{ (unallocatedCreditAmount ?? 0) > 0
            ? $t('creditNoteBuilder.remainderOnlyBody', { amount: formatEuros(unallocatedCreditAmount ?? 0) })
            : $t('creditNoteBuilder.mixedVatRemainderOnlyBody') }}
        </AlertDescription>
      </Alert>

      <Alert v-else-if="(unallocatedCreditAmount ?? 0) > 0" variant="warning" class="mb-4">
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
              <tr v-for="(item, index) in invoice.items" :key="positionOf(item, index)" class="border-b border-border align-top" :class="!creditFullRemainder && !isCredited(positionOf(item, index)) && (!selectable || taken[index]) ? '' : 'text-ink-2'">
                <td v-if="selectable" class="py-2"><Checkbox v-model="taken[index]" :disabled="creditFullRemainder || isCredited(positionOf(item, index))" :aria-label="item.title" /></td>
                <td class="py-2">
                  {{ item.title }}
                  <span v-if="item.description" class="block text-small text-ink-2">{{ item.description }}</span>
                  <span v-if="isCredited(positionOf(item, index))" class="block text-small text-ink-2">{{ $t('creditNoteBuilder.alreadyCredited') }}</span>
                </td>
                <td class="py-2 text-right tabular-nums">{{ item.quantity }}</td>
                <td class="py-2 text-right font-semibold tabular-nums">−{{ formatEuros(item.gross) }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="!cancelledMode && !creditFullRemainder" class="m-0 text-small text-ink-2">{{ $t('creditNoteBuilder.wholePositionsOnly') }}</p>
          <label v-if="!cancelledMode && canCreditFullRemainder && !remainderOnly" class="flex items-center gap-2">
            <Checkbox v-model="creditFullRemainder" />
            {{ $t('creditNoteBuilder.creditFullRemainder', { amount: formatEuros(creditable) }) }}
          </label>

          <div v-if="cancelledMode" class="grid gap-2">
            <label v-if="unpaidFree > 0 && creditable > 0" class="flex items-center gap-2">
              <Checkbox v-model="creditFreeOnly" />
              {{ $t('creditNoteBuilder.creditUnpaidFreeOnly', { amount: formatEuros(unpaidFree) }) }}
            </label>
            <p v-else-if="unpaidFree > 0" class="m-0 text-small text-ink-2 tabular-nums">
              {{ $t('creditNoteBuilder.unpaidFreeOnlyNote', { amount: formatEuros(unpaidFree) }) }}
            </p>
            <template v-if="!freeOnlyActive">
              <p v-if="unpaidPartial > 0" class="m-0 text-small text-ink-2 tabular-nums">
                {{ $t('creditNoteBuilder.unpaidCancelledNote', { amount: formatEuros(unpaidPartial) }) }}
              </p>
              <Field :label="$t('creditNoteBuilder.refundAmount')" :error="errors.refund_amount">
                <InputGroup class="w-[180px]">
                  <InputGroupInput v-model="refundInput" class="tabular-nums" type="text" inputmode="decimal" required />
                  <InputGroupAddon align="inline-end">€</InputGroupAddon>
                </InputGroup>
              </Field>
            </template>
          </div>

          <div class="flex items-start gap-8 max-[640px]:flex-col max-[640px]:gap-4">
            <Field class="min-w-0 flex-1 max-[640px]:w-full" :label="$t('quotes.outro')">
              <LetterField v-model="form.outro" />
            </Field>
            <div class="grid w-[320px] max-w-full grid-cols-[1fr_auto] gap-x-6 border-t border-foreground pt-3 text-title font-semibold tabular-nums max-[640px]:w-full">
              <span>{{ $t('creditNoteBuilder.kind') }}</span>
              <span class="text-right">−{{ formatEuros(amount) }}</span>
            </div>
          </div>
          <p v-if="over" class="m-0 text-right text-small text-destructive">
            {{ cancelledMode ? $t('creditNoteBuilder.exceedsRefund', { amount: formatEuros(creditable) }) : $t('creditNoteBuilder.exceeds', { amount: formatEuros(creditable) }) }}
          </p>
          <p v-if="stripeRefundAmount !== null" class="m-0 text-right text-small text-ink-2 tabular-nums">{{ $t('creditNoteBuilder.stripeRefundCap', { amount: formatEuros(stripeRefundAmount) }) }}</p>

          <Field :label="$t('creditNoteBuilder.reason')" :error="errors.reason ?? errors.positions ?? errors.amount ?? errors.refund_amount">
            <Textarea v-model="form.reason" rows="3" maxlength="1000" required />
          </Field>

          <label class="flex items-center gap-2">
            <Checkbox v-model="form.send" />
            {{ $t('creditNoteBuilder.send') }}
          </label>

          <label v-if="invoice.hasStripePayment && effectiveRefundAmount > 0" class="flex items-center gap-2">
            <Checkbox v-model="form.without_stripe_refund" />
            {{ $t('creditNoteBuilder.withoutStripeRefund') }}
          </label>

          <Alert v-if="invoice.hasStripePayment && effectiveRefundAmount > 0 && form.without_stripe_refund" variant="warning">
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
