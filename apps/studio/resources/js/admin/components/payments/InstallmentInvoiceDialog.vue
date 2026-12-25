<script setup lang="ts">
/*
 * AURIC-88. Die Rechnungsnummer ist vergeben, sobald der Server antwortet;
 * danach bleibt nur Storno. Der Empfänger ist der Hauptkontakt, denn den
 * schreibt IssueInvoice auf die Rechnung.
 */
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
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

const props = defineProps<{
  installment: { id: string; label: string; amount: number | string }
  people: Pick<App.Crm.Data.CasePersonData, 'name' | 'role' | 'erased'>[]
  bare?: boolean
}>()

const open = defineModel<boolean>('open', { default: false })
const form = useForm({})
const { t } = useI18n()

const recipient = computed(() => {
  const primary = props.people.find((person) => person.role === 'primary')
  if (!primary) return t('payments.issueNoRecipient')
  return primary.erased ? t('payments.issueRecipientErased') : primary.name
})
const error = computed(() => Object.values(form.errors)[0])

watch(open, (value) => {
  if (!value) form.clearErrors()
})

function submit() {
  if (form.processing) return
  form.post(`/raten/${props.installment.id}/rechnung`, {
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
        <DialogTitle>{{ $t('payments.issueTitle', { label: installment.label }) }}</DialogTitle>
        <DialogDescription>
          <span class="block">{{ recipient }} · {{ formatEuros(Number(installment.amount)) }}</span>
          <span class="mt-2 block">{{ $t('payments.issueConsequence') }}</span>
        </DialogDescription>
      </DialogHeader>

      <DialogBody v-if="error">
        <p role="alert" class="m-0 text-small text-destructive">{{ error }}</p>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto max-sm:h-11" type="button" :disabled="form.processing" @click="submit">
          {{ $t('payments.issueInvoice') }}
        </Button>
        <DialogClose as-child>
          <Button class="max-sm:h-11" variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
