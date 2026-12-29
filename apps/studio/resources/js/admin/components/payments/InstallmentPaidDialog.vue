<script setup lang="ts">
import { computed, nextTick, onUnmounted, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import {
  SlideOver,
  SlideOverBody,
  SlideOverClose,
  SlideOverContent,
  SlideOverDescription,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
  SlideOverTrigger,
} from '@/ui/slide-over'
import { DatePicker } from '@/ui/date-picker'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { centsToEuros, eurosToCents, formatEuros } from '@/lib/money'
import { isoDate, isPriorYear } from '@/admin/lib/dates'

const props = defineProps<{
  installmentId?: string
  invoiceId?: string
  subject: string
  recipient?: string | null
  recipientEmail?: string | null
  mailBlocker?: string | null
  remaining: number
  imported?: boolean
  primary?: boolean
  triggerClass?: string
  bare?: boolean
}>()

const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()

const canSendThanks = computed(() => !props.imported && !!props.recipientEmail && !props.mailBlocker)
const showThanksSection = computed(() => !props.imported && (!!props.recipientEmail || !!props.mailBlocker))

const form = useForm({
  amount: centsToEuros(props.remaining),
  paid_on: isoDate(new Date()),
  method: 'transfer',
  reference: '',
  send_thanks: canSendThanks.value,
})

const installmentError = computed(() => (form.errors as Record<string, string | undefined>).installment)
const parsedAmount = computed(() => {
  const cents = eurosToCents(form.amount)
  return cents !== null && !Number.isNaN(cents) ? cents : null
})
const isPartial = computed(() => parsedAmount.value !== null && parsedAmount.value > 0 && parsedAmount.value < props.remaining)
const remainingAfter = computed(() => (parsedAmount.value !== null ? Math.max(0, props.remaining - parsedAmount.value) : 0))

const thanksHint = computed(() => {
  if (props.mailBlocker) return props.mailBlocker
  if (!form.send_thanks) return t('payments.markPaidNoMail')
  const who = props.recipient || props.recipientEmail || ''
  if (isPartial.value && parsedAmount.value !== null) {
    return t('payments.markPaidThanksPartial', {
      recipient: who,
      paid: formatEuros(parsedAmount.value),
      remaining: formatEuros(remainingAfter.value),
    })
  }
  return t('payments.markPaidThanksTo', { recipient: who })
})

let expectedRemaining = props.remaining
let unmounted = false

onUnmounted(() => {
  unmounted = true
})

watch(open, (isOpen) => {
  if (!isOpen) return
  expectedRemaining = props.remaining
  form.amount = centsToEuros(props.remaining)
  form.send_thanks = canSendThanks.value
  form.clearErrors()
})

function submit() {
  const amount = eurosToCents(form.amount)

  if (amount === null || Number.isNaN(amount)) {
    form.setError('amount', t('common.invalid.amount'))
    return
  }

  form.clearErrors('amount')

  const endpoint = props.invoiceId
    ? `/rechnungen/${props.invoiceId}/zahlung`
    : `/raten/${props.installmentId}/bezahlt`

  form
    .transform((data) => ({
      ...data,
      amount,
      expected_remaining: expectedRemaining,
      send_thanks: canSendThanks.value ? Boolean(data.send_thanks) : false,
    }))
    .post(endpoint, {
      preserveScroll: true,
      onSuccess: () => {
        form.reset()
        open.value = false
      },
      onError: (errors) => {
        if (errors.installment) {
          open.value = false
          toast.error(errors.installment)
          return
        }

        nextTick(() => {
          if (unmounted) {
            const message = errors.amount ?? Object.values(errors)[0]
            if (message) toast.error(message)
            return
          }

          expectedRemaining = props.remaining
        })
      },
    })
}
</script>

<template>
  <SlideOver v-model:open="open">
    <SlideOverTrigger v-if="!bare" as-child>
      <Button :variant="primary ? 'default' : 'outline'" type="button" :class="triggerClass">{{ $t('payments.markPaid') }}</Button>
    </SlideOverTrigger>

    <SlideOverContent width="md">
      <SlideOverHeader>
        <SlideOverTitle>{{ $t('payments.markPaidTitle') }}</SlideOverTitle>
        <SlideOverDescription>{{ [subject, recipient, formatEuros(remaining)].filter(Boolean).join(', ') }}</SlideOverDescription>
      </SlideOverHeader>

      <SlideOverBody>
        <form id="installment-paid-form" class="grid gap-4" @submit.prevent="submit">
          <Field v-slot="{ id }" :label="$t('payments.markPaidAmount')" :error="form.errors.amount">
            <InputGroup>
              <InputGroupInput
                :id="id"
                v-model="form.amount"
                class="tabular-nums"
                type="text"
                inputmode="decimal"
                required
              />
              <InputGroupAddon align="inline-end">€</InputGroupAddon>
            </InputGroup>
          </Field>

          <Field v-slot="{ id }" :label="$t('payments.markPaidDate')" :error="form.errors.paid_on">
            <DatePicker :id="id" v-model="form.paid_on" required />
            <p v-if="isPriorYear(form.paid_on) && !form.errors.paid_on" role="status" class="m-0 text-small text-due">
              {{ $t('payments.paidOnPriorYear') }}
            </p>
          </Field>

          <Field v-slot="{ id }" :label="$t('payments.markPaidMethod')" :error="form.errors.method">
            <Select v-model="form.method">
              <SelectTrigger :id="id">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="transfer">{{ $t('payments.markPaidMethodTransfer') }}</SelectItem>
                <SelectItem value="cash">{{ $t('payments.markPaidMethodCash') }}</SelectItem>
                <SelectItem value="paypal">{{ $t('payments.markPaidMethodPaypal') }}</SelectItem>
              </SelectContent>
            </Select>
          </Field>

          <Field v-slot="{ id }" :label="$t('payments.markPaidReference')" :error="form.errors.reference">
            <Input :id="id" v-model="form.reference" type="text" />
          </Field>

          <label
            v-if="showThanksSection"
            class="flex cursor-pointer items-start gap-4 rounded-[var(--r)] border border-border p-4"
            :class="!canSendThanks && 'cursor-default opacity-60'"
          >
            <Checkbox
              :model-value="canSendThanks && form.send_thanks"
              :disabled="!canSendThanks"
              class="mt-1"
              @update:model-value="(value) => (form.send_thanks = value === true)"
            />
            <span class="flex min-w-0 flex-1 flex-col gap-1">
              <span class="text-body font-semibold text-foreground">{{ $t('payments.markPaidThanks') }}</span>
              <span class="text-small text-ink-2">{{ thanksHint }}</span>
            </span>
          </label>

          <p v-if="installmentError" role="alert" class="m-0 text-small text-destructive">{{ installmentError }}</p>
        </form>
      </SlideOverBody>

      <SlideOverFooter>
        <SlideOverClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </SlideOverClose>
        <Button type="submit" form="installment-paid-form" :disabled="form.processing" :state="form.processing ? 'loading' : 'idle'">
          {{ isPartial ? $t('payments.markPaidPartialSubmit') : $t('payments.markPaidSubmit') }}
        </Button>
      </SlideOverFooter>
    </SlideOverContent>
  </SlideOver>
</template>
