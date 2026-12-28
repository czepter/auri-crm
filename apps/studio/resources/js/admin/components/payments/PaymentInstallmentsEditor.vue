<script setup lang="ts">
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Label } from '@/ui/label'
import { isPriorYear } from '@/admin/lib/dates'

export type PaymentInstallmentRow = {
  id: string | null
  dueOn: string
  amount: string
  status: 'scheduled' | 'paid'
  paidOn?: string
  wasPaid?: boolean
  invoiceNumber: string | null
  quoteNumber?: string | null
  unclear?: boolean
}

const installments = defineModel<PaymentInstallmentRow[]>({ required: true })

withDefaults(defineProps<{ canAdd?: boolean; errors?: Record<string, string> }>(), { canAdd: true, errors: () => ({}) })

function addRow() {
  installments.value = [
    ...installments.value,
    { id: null, dueOn: '', amount: '', status: 'scheduled', invoiceNumber: null },
  ]
}

function removeRow(index: number) {
  installments.value = installments.value.filter((_, i) => i !== index)
}

function setStatus(installment: PaymentInstallmentRow, value: unknown) {
  installment.status = value as PaymentInstallmentRow['status']
}
</script>

<template>
  <div>
    <div v-for="(installment, index) in installments" :key="index" class="card static grp">
      <div class="cardhead">
        <span class="kick">{{ installment.invoiceNumber ?? `${$t('payments.installments')} ${index + 1}` }}</span>
        <Button
          v-if="installment.invoiceNumber === null"
          variant="outline"
          tone="accent"
          type="button"
          @click="removeRow(index)"
        >{{ $t('common.remove') }}</Button>
      </div>

      <div v-if="installment.quoteNumber || installment.unclear" class="text-small text-ink-2">
        {{ installment.quoteNumber ? $t('quotePayments.quote', { number: installment.quoteNumber }) : $t('quotePayments.unclearRate') }}
      </div>

      <div class="fgrid">
        <div class="fld">
          <Label :for="`installment-due-${index}`">{{ $t('payments.dueOn') }}</Label>
          <DatePicker :id="`installment-due-${index}`" v-model="installment.dueOn" required />
        </div>
        <div class="fld">
          <Label :for="`installment-amount-${index}`">{{ $t('payments.amount') }}</Label>
          <span v-if="installment.invoiceNumber !== null" class="tabular-nums">{{ installment.amount }} €</span>
          <InputGroup v-else>
            <InputGroupInput
              :id="`installment-amount-${index}`"
              v-model="installment.amount"
              class="tabular-nums"
              type="text"
              inputmode="decimal"
              :aria-invalid="!!errors[`installments.${index}.amount`] || undefined"
              required
            />
            <InputGroupAddon align="inline-end">€</InputGroupAddon>
          </InputGroup>
          <p v-if="errors[`installments.${index}.amount`]" role="alert" class="m-0 text-small text-destructive">
            {{ errors[`installments.${index}.amount`] }}
          </p>
        </div>
        <div v-if="installment.invoiceNumber === null" class="fld">
          <Label :for="`installment-status-${index}`">{{ $t('payments.status') }}</Label>
          <Select
            :model-value="installment.status"
            @update:model-value="(value) => setStatus(installment, value)"
          >
            <SelectTrigger :id="`installment-status-${index}`">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="scheduled">{{ $t('payments.statusScheduled') }}</SelectItem>
              <SelectItem value="paid">{{ $t('payments.statusPaid') }}</SelectItem>
            </SelectContent>
          </Select>
        </div>
        <div v-if="installment.invoiceNumber === null && installment.status === 'paid' && !installment.wasPaid" class="fld">
          <Label :for="`installment-paid-${index}`">{{ $t('payments.markPaidDate') }}</Label>
          <DatePicker :id="`installment-paid-${index}`" v-model="installment.paidOn" required />
          <p v-if="errors[`installments.${index}.paid_on`]" role="alert" class="m-0 text-small text-destructive">
            {{ errors[`installments.${index}.paid_on`] }}
          </p>
          <p v-else-if="isPriorYear(installment.paidOn)" role="status" class="m-0 text-small text-due">
            {{ $t('payments.paidOnPriorYear') }}
          </p>
        </div>
      </div>
    </div>

    <Button v-if="canAdd" variant="outline" type="button" @click="addRow">{{ $t('payments.addInstallment') }}</Button>
  </div>
</template>
