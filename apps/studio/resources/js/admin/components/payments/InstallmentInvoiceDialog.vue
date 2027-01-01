<script setup lang="ts">
/*
 * AURIC-88. Die Rechnungsnummer ist vergeben, sobald der Server antwortet;
 * danach bleibt nur Storno. Der Empfänger ist der Hauptkontakt, denn den
 * schreibt IssueInvoice auf die Rechnung. Ohne ihn verweigert der Server
 * das Ausstellen (AURIC-357).
 */
import { computed, ref, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { Field } from '@/ui/field'
import { RadioGroup, RadioGroupItem } from '@/ui/radio-group'
import { formatEuros } from '@/lib/money'
import { deviationText } from './deviation'
import {
  Dialog,
  DialogBody,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/ui/dialog'

const props = defineProps<{
  installment: {
    id: string
    label: string
    amount: number | string
    invoiceId?: string | null
    unclear?: boolean
    deviation?: App.Payments.Data.PaymentInstallmentData['deviation']
    doubleBilling?: App.Payments.Data.PaymentInstallmentData['doubleBilling']
    serviceDate?: string | null
  }
  projectId: string
  people: Pick<App.Crm.Data.CasePersonData, 'name' | 'role' | 'erased'>[]
  acceptedQuotes?: { id: string; number: string | null; gross: number }[]
  bare?: boolean
}>()

const open = defineModel<boolean>('open', { default: false })
const form = useForm({ service_on: '' })
const serviceOn = computed({
  get: () => form.service_on || props.installment.serviceDate || '',
  set: (date: string) => { form.service_on = date },
})
const assignForm = useForm({ quote_id: '' })
const chosenQuote = ref('')
const { t } = useI18n()

const assignOnly = computed(() => Boolean(props.installment.invoiceId))
const primary = computed(() => props.people.find((person) => person.role === 'primary'))
const blocked = computed(() => !assignOnly.value && (!primary.value || primary.value.erased))
const unclearBlocked = computed(() => !blocked.value && !!props.installment.unclear)
const recipient = computed(() => {
  if (!primary.value) return t('payments.issueNoRecipient')
  return primary.value.erased ? t('payments.issueRecipientErased') : primary.value.name
})
const error = computed(() => Object.values(form.errors)[0] ?? Object.values(assignForm.errors)[0])

watch(open, (value) => {
  if (!value) {
    form.clearErrors()
    assignForm.clearErrors()
    form.reset()
    chosenQuote.value = ''
  }
})

function assignQuote() {
  if (!chosenQuote.value || assignForm.processing) return
  assignForm.quote_id = chosenQuote.value
  assignForm.patch(`/raten/${props.installment.id}/angebot`, {
    preserveScroll: true,
    onSuccess: () => {
      chosenQuote.value = ''
      if (assignOnly.value) open.value = false
    },
  })
}

function submit() {
  if (form.processing || unclearBlocked.value || assignOnly.value) return
  form
    .transform(() => ({ service_on: serviceOn.value || null }))
    .post(`/raten/${props.installment.id}/rechnung`, {
    preserveScroll: true,
    onSuccess: () => (open.value = false),
  })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger v-if="!bare" as-child>
      <slot />
    </DialogTrigger>

    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ assignOnly ? $t('payments.assignQuote') : $t('payments.issueTitle', { label: installment.label }) }}</DialogTitle>
        <DialogDescription>
          <span class="block">{{ assignOnly ? installment.label : recipient }} · {{ formatEuros(Number(installment.amount)) }}</span>
          <span v-if="!assignOnly && !blocked && !unclearBlocked" class="mt-2 block">{{ $t('payments.issueConsequence') }}</span>
          <span v-if="unclearBlocked" class="mt-2 block [overflow-wrap:anywhere]">{{ $t('payments.issueUnclearQuote') }}</span>
          <span v-if="!assignOnly && !blocked && installment.doubleBilling" class="mt-2 block font-semibold text-foreground [overflow-wrap:anywhere]">
            {{ $t('payments.doubleBilling', { number: installment.doubleBilling.quote, billed: formatEuros(installment.doubleBilling.billed), excess: formatEuros(installment.doubleBilling.excess) }) }}
          </span>
          <span v-if="!assignOnly && !blocked && installment.deviation" class="mt-2 block [overflow-wrap:anywhere]">{{ deviationText($t, installment.deviation) }}</span>
        </DialogDescription>
      </DialogHeader>

      <DialogBody v-if="blocked">
        <Link class="text-ring underline" :href="`/auftraege/${projectId}#kunde`" @click="open = false">{{ $t('payments.issuePickPrimary') }}</Link>
      </DialogBody>

      <DialogBody v-else-if="unclearBlocked && acceptedQuotes?.length">
        <RadioGroup v-model="chosenQuote" class="grid gap-2">
          <label v-for="quote in acceptedQuotes" :key="quote.id" class="flex min-h-11 min-w-0 items-center gap-2 text-small">
            <RadioGroupItem :value="quote.id" class="shrink-0" />
            <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ $t('quotePayments.quote', { number: quote.number }) }}</span>
            <span class="shrink-0 tabular-nums">{{ formatEuros(quote.gross) }}</span>
          </label>
        </RadioGroup>
        <Button class="mt-4 max-sm:h-11" :variant="assignOnly ? 'default' : 'secondary'" type="button" :disabled="!chosenQuote || assignForm.processing" @click="assignQuote">
          {{ $t('payments.assignQuote') }}
        </Button>
        <p v-if="error" role="alert" class="mt-2 mb-0 text-small text-destructive">{{ error }}</p>
      </DialogBody>

      <DialogBody v-else-if="!assignOnly">
        <Field v-slot="{ id }" :label="$t('payments.serviceOn')" :error="form.errors.service_on">
          <DatePicker :id="id" v-model="serviceOn" />
        </Field>
        <p v-if="error && !form.errors.service_on" role="alert" class="mt-2 mb-0 text-small text-destructive">{{ error }}</p>
      </DialogBody>

      <DialogBody v-else-if="error">
        <p role="alert" class="m-0 text-small text-destructive">{{ error }}</p>
      </DialogBody>

      <DialogFooter>
        <Button v-if="!assignOnly" class="ml-auto max-sm:h-11" type="button" :disabled="blocked || unclearBlocked || form.processing" @click="submit">
          {{ $t('payments.issueInvoice') }}
        </Button>
        <DialogClose as-child>
          <Button :class="['max-sm:h-11', assignOnly && 'ml-auto']" variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
