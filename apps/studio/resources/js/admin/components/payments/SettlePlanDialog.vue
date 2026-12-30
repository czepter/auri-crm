<script setup lang="ts">/*
 * #418. Jede Rate mit dem, was mit ihr passiert: nicht ausgestellt wird
 * gelöscht, ausgestellt und offen storniert, bezahlt behalten. Nur die
 * bezahlte oder teilbezahlte Rate hat eine Wahl, und nur sie bekommt ein Feld.
 */
import { computed, reactive, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Alert, AlertDescription } from '@/ui/alert'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import {
  Dialog,
  DialogBody,
  DialogClose,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { centsToEuros, eurosToCents, formatEuros } from '@/lib/money'

const props = defineProps<{ plan: App.Payments.Data.PaymentPlanData }>()
const { t } = useI18n()

type Row = App.Payments.Data.PaymentInstallmentData

const open = ref(false)
const confirmingSkipStripe = ref(false)

const rows = computed(() => props.plan.installments.filter((row) => row.status !== 'cancelled'))

const canChoose = (row: Row) => row.settleCreditable > 0

const choices = reactive<Record<string, { action: 'keep' | 'credit'; amount: string; withoutStripeRefund: boolean }>>(
  Object.fromEntries(
    props.plan.installments
      .filter((row) => row.status !== 'cancelled' && canChoose(row))
      .map((row) => [row.id, { action: 'keep' as const, amount: centsToEuros(row.settleCreditable), withoutStripeRefund: false }]),
  ),
)

function outcome(row: Row): string {
  if (row.paidAmount > 0) {
    return 'settleKeep'
  }

  return row.invoiceNumber ? 'settleVoid' : 'settleDelete'
}

const form = useForm<{ decisions: Record<string, { action: string; amount?: number; without_stripe_refund?: boolean }> }>({ decisions: {} })

function buildDecisions(): Record<string, { action: string; amount?: number; without_stripe_refund?: boolean }> | null {
  form.clearErrors()
  const decisions: Record<string, { action: string; amount?: number; without_stripe_refund?: boolean }> = {}

  for (const [id, choice] of Object.entries(choices)) {
    if (choice.action === 'credit') {
      const amount = eurosToCents(choice.amount)

      if (amount === null || Number.isNaN(amount)) {
        form.setError(`decisions.${id}.amount` as never, t('common.invalid.amount'))
        return null
      }

      decisions[id] = {
        action: 'credit',
        amount,
        ...(choice.withoutStripeRefund ? { without_stripe_refund: true } : {}),
      }
    } else {
      decisions[id] = { action: 'keep' }
    }
  }

  return decisions
}

const hasStripeSkip = computed(() =>
  rows.value.some((row) => row.settledVia === 'stripe' && choices[row.id]?.action === 'credit' && choices[row.id]?.withoutStripeRefund),
)

function doSubmit() {
  confirmingSkipStripe.value = false
  const decisions = buildDecisions()
  if (decisions === null) return

  form
    .transform(() => ({ decisions }))
    .post(`/zahlungsplaene/${props.plan.id}/abwickeln`, {
      onSuccess: () => (open.value = false),
    })
}

function submit() {
  const decisions = buildDecisions()
  if (decisions === null) return

  if (hasStripeSkip.value) {
    confirmingSkipStripe.value = true
    return
  }

  doSubmit()
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger as-child>
      <Button variant="outline" type="button">{{ $t('payments.settle') }}</Button>
    </DialogTrigger>

    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('payments.settle') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form id="settle-plan-form" class="grid gap-2" @submit.prevent="submit">
          <div v-for="row in rows" :key="row.id" class="grid gap-1 text-small">
            <div class="flex items-center gap-2">
              <span class="flex-1">{{ row.label }}</span>
              <span class="w-[100px] flex-none text-right font-semibold tabular-nums">{{ formatEuros(row.amount) }}</span>

              <template v-if="canChoose(row)">
                <Select
                  :model-value="choices[row.id].action"
                  @update:model-value="(value) => (choices[row.id].action = value === 'credit' ? 'credit' : 'keep')"
                >
                  <SelectTrigger class="w-[130px]">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="keep">{{ $t('payments.settleKeep') }}</SelectItem>
                    <SelectItem value="credit">{{ $t('payments.settleCredit') }}</SelectItem>
                  </SelectContent>
                </Select>

                <InputGroup v-if="choices[row.id].action === 'credit'" class="w-[120px]">
                  <InputGroupInput v-model="choices[row.id].amount" class="tabular-nums" type="text" inputmode="decimal" required />
                  <InputGroupAddon align="inline-end">€</InputGroupAddon>
                </InputGroup>
              </template>

              <span v-else class="w-[130px] flex-none text-small text-ink-2">{{ row.status === 'credited' && row.paidAmount === 0 ? row.statusLabel : $t(`payments.${outcome(row)}`) }}</span>
            </div>
            <p v-if="row.status === 'partial' && row.remaining > 0" class="m-0 text-small text-ink-2">
              {{ $t(row.invoiceNumber ? 'payments.settlePartialVoidNote' : 'payments.settlePartialWaiveNote', { amount: formatEuros(row.remaining) }) }}
            </p>
            <label v-if="canChoose(row) && choices[row.id].action === 'credit' && row.settledVia === 'stripe'" class="mt-1 flex items-center gap-2">
              <Checkbox v-model="choices[row.id].withoutStripeRefund" />
              {{ $t('creditNoteBuilder.withoutStripeRefund') }}
            </label>
            <Alert v-if="canChoose(row) && choices[row.id].action === 'credit' && row.settledVia === 'stripe' && choices[row.id].withoutStripeRefund" variant="warning" class="mt-1">
              <AlertDescription>{{ $t('creditNoteBuilder.withoutStripeRefundWarning') }}</AlertDescription>
            </Alert>
          </div>

          <Alert v-if="plan.openFreeInvoices?.length" variant="warning">
            <AlertDescription>
              <span v-for="entry in plan.openFreeInvoices" :key="entry.invoiceNumber" class="block">
                {{ $t('payments.settleOpenFreeInvoiceNote', { number: entry.invoiceNumber, amount: formatEuros(entry.amount) }) }}
              </span>
            </AlertDescription>
          </Alert>

          <p v-if="Object.keys(form.errors).length" role="alert" class="text-small text-destructive">{{ Object.values(form.errors)[0] }}</p>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto" type="submit" form="settle-plan-form" :disabled="form.processing">
          {{ $t('payments.settleSubmit') }}
        </Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>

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
</template>
