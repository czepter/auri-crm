<script setup lang="ts">
/*
 * #408. Die Art entscheidet, was mit dem Betrag passiert — Korrektur gibt
 * ihn als neue Rate zurück, Wegfall senkt die Plansumme. Beides ist nicht
 * rückholbar, deshalb ein Dialog und kein Knopf allein.
 */
import { watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Alert, AlertDescription } from '@/ui/alert'
import { Button } from '@/ui/button'
import { formatEuros } from '@/lib/money'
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
import { Field } from '@/ui/field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Textarea } from '@/ui/textarea'

const props = defineProps<{ invoiceId: string; number: string; recipient?: string | null; amount: number; finalNumber?: string | null; bare?: boolean }>()

const open = defineModel<boolean>('open', { default: false })
const form = useForm({ kind: '', reason: '' })

watch(open, (value) => {
  if (value) return
  form.reset()
  form.clearErrors()
})

function submit() {
  form.post(`/rechnungen/${props.invoiceId}/storno`, {
    preserveScroll: true,
    onSuccess: () => (open.value = false),
  })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger v-if="!bare" as-child>
      <Button variant="outline" tone="destructive" type="button" class="border-destructive text-destructive hover:border-destructive max-sm:h-11">{{ $t('payments.stornoAction') }}</Button>
    </DialogTrigger>

    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('payments.stornoTitle', { number }) }}</DialogTitle>
        <DialogDescription>
          <span class="block">{{ [recipient, formatEuros(amount)].filter(Boolean).join(' · ') }}</span>
          <span class="mt-2 block">{{ $t('payments.stornoConsequence') }}</span>
        </DialogDescription>
      </DialogHeader>

      <DialogBody>
        <Alert v-if="finalNumber" variant="destructive" class="mb-4">
          <AlertDescription>{{ $t('payments.stornoFinalWarning', { number: finalNumber }) }}</AlertDescription>
        </Alert>

        <form id="installment-storno-form" class="grid gap-4" @submit.prevent="submit">
          <Field v-slot="{ id }" :label="$t('payments.stornoKind')" :error="form.errors.kind">
            <Select v-model="form.kind">
              <SelectTrigger :id="id"><SelectValue placeholder="—" /></SelectTrigger>
              <SelectContent>
                <SelectItem value="correction">{{ $t('payments.stornoKindCorrection') }}</SelectItem>
                <SelectItem value="void">{{ $t('payments.stornoKindVoid') }}</SelectItem>
              </SelectContent>
            </Select>
          </Field>

          <Field v-slot="{ id }" :label="$t('payments.stornoReason')" :error="form.errors.reason">
            <Textarea :id="id" v-model="form.reason" rows="3" required />
          </Field>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto max-sm:h-11" tone="destructive" type="submit" form="installment-storno-form" :disabled="form.processing || !form.kind">
          {{ $t('payments.stornoSubmit') }}
        </Button>
        <DialogClose as-child>
          <Button class="max-sm:h-11" variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
