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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Textarea } from '@/ui/textarea'
import { eurosToCents } from '@/lib/money'
import InvoiceTargetTypeahead from '@/admin/components/payments/InvoiceTargetTypeahead.vue'
import { legacyDocumentUrl, MAX_FILE_BYTES } from '@/admin/lib/legacyDocument'

const NO_PROJECT = 'none'

const props = defineProps<{
  type: 'contract' | 'other'
  contactId?: string
  projects?: { id: string; name: string }[]
}>()

const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()

const form = useForm<{ number: string; issued_on: string; amount: string; case_id: string; contact_id: string; note: string; file: File | null }>({
  number: '',
  issued_on: '',
  amount: '',
  case_id: NO_PROJECT,
  contact_id: '',
  note: '',
  file: null,
})
const picked = ref<string | null>(null)
const target = ref<App.Crm.Data.CaseSuggestionData | null>(null)
const recipient = ref<App.Crm.Data.ContactSuggestionData | null>(null)
const fileField = ref<HTMLElement | null>(null)

// The error row opens over 200 ms; scrolling earlier stops short of it.
watch(() => form.errors.file, (error) => error && setTimeout(() => fileField.value?.scrollIntoView({ block: 'end' }), 220))

function clearFile() {
  form.file = null
  picked.value = null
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

  if (amount !== null && Number.isNaN(amount)) {
    form.setError('amount', t('common.invalid.amount'))
    return
  }

  form.clearErrors('amount')

  form
    .transform((data) => ({
      ...data,
      contact_id: props.contactId ?? recipient.value?.id ?? null,
      number: data.number || null,
      amount,
      case_id: props.contactId ? (data.case_id === NO_PROJECT ? null : data.case_id) : target.value?.id ?? null,
      note: data.note || null,
    }))
    .post(legacyDocumentUrl(props.type), {
      preserveScroll: true,
      forceFormData: true,
      onSuccess: () => {
        form.reset()
        picked.value = null
        target.value = null
        recipient.value = null
        open.value = false
      },
    })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t(`uploads.${type}`) }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form id="legacy-document-form" class="grid gap-4" @submit.prevent="submit">
          <div ref="fileField" class="min-w-0">
            <Field :label="$t('uploads.file')" :error="form.errors.file">
              <div class="flex min-w-0 items-center gap-2">
                <DropArea class="min-w-0 flex-1" accept=".pdf,.jpg,.jpeg,.png" @files="pick">
                  <span class="min-w-0 truncate text-body">{{ picked ?? $t('common.drop') }}</span>
                </DropArea>
                <Button v-if="picked || form.errors.file" class="shrink-0" variant="ghost" type="button" @click="clearFile">{{ $t('common.remove') }}</Button>
              </div>
            </Field>
          </div>

          <Field v-slot="{ id }" :label="$t('uploads.number')" :error="form.errors.number">
            <Input :id="id" v-model="form.number" type="text" maxlength="64" />
          </Field>

          <Field v-slot="{ id }" :label="$t('uploads.issuedOn')" :error="form.errors.issued_on">
            <DatePicker :id="id" v-model="form.issued_on" required />
          </Field>

          <Field v-slot="{ id }" :label="$t('uploads.amount')" :error="form.errors.amount">
            <InputGroup>
              <InputGroupInput :id="id" v-model="form.amount" class="tabular-nums" type="text" inputmode="decimal" />
              <InputGroupAddon align="inline-end">€</InputGroupAddon>
            </InputGroup>
          </Field>

          <Field v-if="!contactId" :label="$t('invoicesCreate.recipient')" :error="form.errors.contact_id ?? form.errors.case_id">
            <InvoiceTargetTypeahead v-model:project="target" v-model:contact="recipient" :rates="{}" :billable="[]" />
          </Field>

          <Field v-else-if="projects?.length" v-slot="{ id }" :label="$t('uploads.project')" :error="form.errors.case_id">
            <Select v-model="form.case_id">
              <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem :value="NO_PROJECT">{{ $t('uploads.noProject') }}</SelectItem>
                <SelectItem v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</SelectItem>
              </SelectContent>
            </Select>
          </Field>

          <Field v-slot="{ id }" :label="$t('uploads.note')" :error="form.errors.note">
            <Textarea :id="id" v-model="form.note" maxlength="2000" />
          </Field>

        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto" type="submit" form="legacy-document-form" :disabled="form.processing || !!form.errors.file || (!contactId && !target && !recipient)" :state="form.processing ? 'loading' : 'idle'">
          {{ $t('uploads.submit') }}
        </Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
