<script setup lang="ts">
import { ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { DatePicker } from '@/ui/date-picker'
import { DropArea } from '@/ui/drop-area'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Textarea } from '@/ui/textarea'
import { centsToEuros, eurosToCents } from '@/lib/money'
import { MAX_FILE_BYTES } from '@/admin/lib/legacyDocument'

const props = defineProps<{
  invoiceId: string
  creditNote?: App.Payments.Data.InvoiceRowData['creditNotes'][number]
}>()

const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()

const form = useForm<{ number: string; issued_on: string; amount: string; reason: string; file: File | null }>({
  number: '',
  issued_on: '',
  amount: '',
  reason: '',
  file: null,
})
const picked = ref<string | null>(null)
const fileField = ref<HTMLElement | null>(null)

watch(open, (value) => {
  if (!value) return
  form.defaults({
    number: props.creditNote?.number ?? '',
    issued_on: props.creditNote?.issuedOn ?? '',
    amount: props.creditNote ? centsToEuros(props.creditNote.amount) : '',
    reason: props.creditNote?.reason ?? '',
    file: null,
  }).reset()
  form.clearErrors()
  picked.value = props.creditNote?.fileName ?? null
}, { immediate: true })

// The error row opens over 200 ms; scrolling earlier stops short of it.
watch(() => form.errors.file, (error) => error && setTimeout(() => fileField.value?.scrollIntoView({ block: 'end' }), 220))

function clearFile() {
  form.file = null
  picked.value = props.creditNote?.fileName ?? null
  form.clearErrors('file')
}

function pick([file]: File[]) {
  clearFile()

  if (file.size > MAX_FILE_BYTES) {
    form.setError('file', t('uploads.tooLarge'))
    return
  }

  form.file = file
  picked.value = file.name
}

function submit() {
  const amount = eurosToCents(form.amount)

  if (amount === null || Number.isNaN(amount)) {
    form.setError('amount', t('common.invalid.amount'))
    return
  }

  form.clearErrors('amount')
  const base = `/rechnungen/${props.invoiceId}/gutschrift`

  form
    .transform((data) => ({
      ...data,
      amount,
      reason: data.reason || null,
      ...(props.creditNote ? { _method: 'put' } : {}),
    }))
    .post(props.creditNote ? `${base}/${props.creditNote.id}/hochgeladen` : `${base}/hochladen`, {
      preserveScroll: true,
      forceFormData: true,
      onSuccess: () => (open.value = false),
    })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ creditNote ? $t('payments.creditNoteRow', { number: creditNote.number }) : $t('creditNoteImport.title') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form id="credit-note-import-form" class="grid gap-4" @submit.prevent="submit">
          <div ref="fileField" class="min-w-0">
            <Field :label="$t('uploads.file')" :error="form.errors.file">
              <div class="flex min-w-0 items-center gap-2">
                <DropArea class="min-w-0 flex-1" accept=".pdf,.jpg,.jpeg,.png" @files="pick">
                  <span class="min-w-0 truncate text-body">{{ picked ?? $t('common.drop') }}</span>
                </DropArea>
                <Button v-if="form.file || form.errors.file" class="shrink-0" variant="ghost" type="button" @click="clearFile">{{ $t('common.remove') }}</Button>
              </div>
            </Field>
          </div>

          <Field v-slot="{ id }" :label="$t('creditNoteImport.number')" :error="form.errors.number">
            <Input :id="id" v-model="form.number" type="text" maxlength="64" required />
          </Field>

          <Field v-slot="{ id }" :label="$t('creditNoteBuilder.date')" :error="form.errors.issued_on">
            <DatePicker :id="id" v-model="form.issued_on" required />
          </Field>

          <Field v-slot="{ id }" :label="$t('payments.creditNoteAmount')" :error="form.errors.amount">
            <InputGroup>
              <InputGroupInput :id="id" v-model="form.amount" class="tabular-nums" type="text" inputmode="decimal" required />
              <InputGroupAddon align="inline-end">€</InputGroupAddon>
            </InputGroup>
          </Field>

          <Field v-slot="{ id }" :label="$t('payments.creditNoteReason')" :error="form.errors.reason">
            <Textarea :id="id" v-model="form.reason" maxlength="1000" />
          </Field>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto" type="submit" form="credit-note-import-form" :disabled="form.processing || !!form.errors.file || (!creditNote && !form.file)" :state="form.processing ? 'loading' : 'idle'">
          {{ $t(creditNote ? 'common.save' : 'uploads.submit') }}
        </Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
