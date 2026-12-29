<script setup lang="ts">
import { nextTick, onUnmounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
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
import { DatePicker } from '@/ui/date-picker'
import { Field } from '@/ui/field'
import { isPriorYear } from '@/admin/lib/dates'

const props = defineProps<{ installmentId: string; currentDate?: string | null; label?: string }>()

const open = ref(false)
const form = useForm({
  paid_on: props.currentDate ?? '',
  expected_paid_on: (props.currentDate ?? null) as string | null,
})
let unmounted = false

onUnmounted(() => {
  unmounted = true
})

watch(open, (isOpen) => {
  if (!isOpen) return
  form.paid_on = props.currentDate ?? ''
  form.expected_paid_on = props.currentDate ?? null
  form.clearErrors()
})

function submit() {
  form.patch(`/raten/${props.installmentId}/eingang`, {
    preserveScroll: true,
    onSuccess: () => (open.value = false),
    onError: (errors) => {
      if (errors.installment) {
        open.value = false
        toast.error(errors.installment)
        return
      }

      nextTick(() => {
        if (unmounted) {
          const message = errors.paid_on ?? Object.values(errors)[0]
          if (message) toast.error(message)
          return
        }

        form.expected_paid_on = props.currentDate ?? null
      })
    },
  })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger as-child>
      <Button variant="outline" type="button" class="max-[640px]:min-h-11">{{ label ?? $t('payments.tickDateAdd') }}</Button>
    </DialogTrigger>

    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ label ?? $t('payments.tickDateAdd') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form :id="`tick-date-form-${installmentId}`" @submit.prevent="submit">
          <Field v-slot="{ id }" :label="$t('payments.markPaidDate')" :error="form.errors.paid_on">
            <DatePicker :id="id" v-model="form.paid_on" required />
            <p v-if="isPriorYear(form.paid_on) && !form.errors.paid_on" role="status" class="m-0 text-small text-due">
              {{ $t('payments.paidOnPriorYear') }}
            </p>
          </Field>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto max-[640px]:min-h-11" type="submit" :form="`tick-date-form-${installmentId}`" :disabled="form.processing || !form.paid_on">{{ $t('common.save') }}</Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button" class="max-[640px]:min-h-11 max-[640px]:px-3">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
