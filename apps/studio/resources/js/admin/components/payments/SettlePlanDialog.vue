<script setup lang="ts">/*
 * #418. Jede Rate mit dem, was mit ihr passiert: nicht ausgestellt wird
 * gelöscht, ausgestellt und offen storniert, bezahlt behalten. Nur die
 * bezahlte Rate hat eine Wahl, und nur sie bekommt ein Feld.
 */
import { computed, reactive, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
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

const rows = computed(() => props.plan.installments.filter((row) => row.status !== 'cancelled'))

const canChoose = (row: Row) => row.settleCreditable > 0

const choices = reactive<Record<string, { action: 'keep' | 'credit'; amount: string }>>(
  Object.fromEntries(
    props.plan.installments
      .filter((row) => row.status !== 'cancelled' && canChoose(row))
      .map((row) => [row.id, { action: 'keep' as const, amount: centsToEuros(row.settleCreditable) }]),
  ),
)

function outcome(row: Row): string {
  if (row.paidAmount > 0) {
    return 'settleKeep'
  }

  return row.invoiceNumber ? 'settleVoid' : 'settleDelete'
}

const form = useForm<{ decisions: Record<string, { action: string; amount?: number }> }>({ decisions: {} })

function submit() {
  form.clearErrors()
  const decisions: Record<string, { action: string; amount?: number }> = {}

  for (const [id, choice] of Object.entries(choices)) {
    if (choice.action === 'credit') {
      const amount = eurosToCents(choice.amount)

      if (amount === null || Number.isNaN(amount)) {
        form.setError(`decisions.${id}.amount` as never, t('common.invalid.amount'))
        return
      }

      decisions[id] = { action: 'credit', amount }
    } else {
      decisions[id] = { action: 'keep' }
    }
  }

  form
    .transform(() => ({ decisions }))
    .post(`/zahlungsplaene/${props.plan.id}/abwickeln`, {
      onSuccess: () => (open.value = false),
    })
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
            <p v-if="row.status === 'partial'" class="m-0 text-small text-ink-2">{{ $t('payments.settlePartialNoCredit') }}</p>
          </div>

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
</template>
