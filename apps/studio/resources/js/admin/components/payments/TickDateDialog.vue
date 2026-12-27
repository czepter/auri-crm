<script setup lang="ts">
import { ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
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
const form = useForm({ paid_on: props.currentDate ?? '' })

watch(open, (isOpen) => {
  if (!isOpen) return
  form.paid_on = props.currentDate ?? ''
  form.clearErrors()
})

function submit() {
  form.patch(`/raten/${props.installmentId}/eingang`, {
    preserveScroll: true,
    onSuccess: () => (open.value = false),
  })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger as-child>
      <Button variant="outline" type="button">{{ label ?? $t('payments.tickDateAdd') }}</Button>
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
        <Button class="ml-auto" type="submit" :form="`tick-date-form-${installmentId}`" :disabled="form.processing || !form.paid_on">{{ $t('common.save') }}</Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
