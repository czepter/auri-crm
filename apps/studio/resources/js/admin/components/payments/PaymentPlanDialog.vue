<script setup lang="ts">
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import PaymentInstallmentsEditor, { type PaymentInstallmentRow } from '@/admin/components/payments/PaymentInstallmentsEditor.vue'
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
import { Field } from '@/ui/field'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { centsToEuros, eurosToCents } from '@/lib/money'

const props = defineProps<{ plan: App.Payments.Data.PaymentPlanData }>()
const { t } = useI18n()

const open = ref(false)

function fromPlan() {
  return {
    total: centsToEuros(props.plan.total),
    installments: props.plan.installments.map((installment): PaymentInstallmentRow => ({
      id: installment.id,
      dueOn: installment.dueOn,
      amount: centsToEuros(installment.amount),
      status: installment.status === 'paid' ? 'paid' : 'scheduled',
      paidOn: '',
      wasPaid: installment.status === 'paid',
      invoiceNumber: installment.invoiceNumber,
      quoteNumber: installment.quoteNumber,
      unclear: installment.unclear,
    })),
  }
}

const form = useForm(fromPlan())

function reset(isOpen: boolean) {
  if (isOpen) {
    const fresh = fromPlan()
    form.defaults(fresh)
    form.reset()
    form.clearErrors()
  }
}

function submit() {
  form.clearErrors()
  const total = eurosToCents(form.total)
  let invalid = false

  if (total === null || Number.isNaN(total)) {
    form.setError('total', t('common.invalid.amount'))
    invalid = true
  }

  const installments = form.installments.map((installment, index) => {
    const amount = eurosToCents(installment.amount)

    if (amount === null || Number.isNaN(amount)) {
      form.setError(`installments.${index}.amount` as never, t('common.invalid.amount'))
      invalid = true
    }

    return {
      public_id: installment.id,
      due_on: installment.dueOn,
      amount: amount ?? 0,
      // An issued row keeps its own status; the controller accepts none for it.
      status: installment.invoiceNumber === null ? installment.status : null,
      paid_on: installment.paidOn || null,
    }
  })

  if (invalid) return

  form
    .transform(() => ({
      total: total!,
      installments,
    }))
    .patch(`/zahlungsplaene/${props.plan.id}`, {
      preserveScroll: true,
      onSuccess: () => (open.value = false),
    })
}
</script>

<template>
  <Dialog v-model:open="open" @update:open="reset">
    <DialogTrigger as-child>
      <Button variant="outline" type="button">{{ $t('common.edit') }}</Button>
    </DialogTrigger>

    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('payments.title') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form id="payment-plan-form" class="grid gap-4" @submit.prevent="submit">
          <Field v-slot="{ id }" :label="$t('payments.total')" :error="form.errors.total">
            <InputGroup>
              <InputGroupInput :id="id" v-model="form.total" class="tabular-nums" type="text" inputmode="decimal" required />
              <InputGroupAddon align="inline-end">€</InputGroupAddon>
            </InputGroup>
          </Field>

          <PaymentInstallmentsEditor v-model="form.installments" :can-add="plan.takesNewRates" :errors="form.errors" />

          <p v-if="Object.keys(form.errors).some((key) => key.startsWith('installments'))" role="alert" class="text-small text-destructive">
            {{ Object.entries(form.errors).find(([key]) => key.startsWith('installments'))?.[1] }}
          </p>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto" type="submit" form="payment-plan-form" :disabled="form.processing">{{ $t('common.save') }}</Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
