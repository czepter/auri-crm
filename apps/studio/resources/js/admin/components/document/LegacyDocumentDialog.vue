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
import { legacyDocumentUrl, MAX_FILE_BYTES } from '@/admin/lib/legacyDocument'

const TYPES = ['invoice', 'quote', 'credit_note', 'contract', 'other']
const NUMBERED = ['invoice', 'quote', 'credit_note']
const NO_PROJECT = 'none'

const props = defineProps<{
  contactId?: string
  projectId?: string
  projects?: { id: string; name: string }[]
}>()

const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()

const form = useForm<{ type: string; number: string; issued_on: string; amount: string; case_id: string; note: string; file: File | null }>({
  type: 'invoice',
  number: '',
  issued_on: '',
  amount: '',
  case_id: props.projectId ?? NO_PROJECT,
  note: '',
  file: null,
})
const picked = ref<string | null>(null)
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
    form.setError('file', t('legacyDocuments.tooLarge'))
    return
  }

  form.file = file
  picked.value = file.name
}

function submit() {
  form
    .transform((data) => ({
      ...data,
      contact_id: props.contactId ?? null,
      number: data.number || null,
      amount: eurosToCents(data.amount),
      case_id: data.case_id === NO_PROJECT ? null : data.case_id,
      note: data.note || null,
    }))
    .post(legacyDocumentUrl(form.type), {
      preserveScroll: true,
      forceFormData: true,
      onSuccess: () => {
        form.reset()
        picked.value = null
        open.value = false
      },
    })
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('legacyDocuments.create') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <form id="legacy-document-form" class="grid gap-4" @submit.prevent="submit">
          <Field v-slot="{ id }" :label="$t('legacyDocuments.type')" :error="form.errors.type">
            <Select v-model="form.type">
              <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem v-for="type in TYPES" :key="type" :value="type">{{ $t(`legacyDocuments.types.${type}`) }}</SelectItem>
              </SelectContent>
            </Select>
          </Field>

          <Field v-slot="{ id }" :label="$t('legacyDocuments.number')" :error="form.errors.number">
            <Input :id="id" v-model="form.number" type="text" maxlength="64" :required="NUMBERED.includes(form.type)" />
          </Field>

          <Field v-slot="{ id }" :label="$t('legacyDocuments.issuedOn')" :error="form.errors.issued_on">
            <DatePicker :id="id" v-model="form.issued_on" required />
          </Field>

          <Field v-slot="{ id }" :label="$t('legacyDocuments.amount')" :error="form.errors.amount">
            <InputGroup>
              <InputGroupInput :id="id" v-model="form.amount" class="tabular-nums" type="text" inputmode="decimal" pattern="\d+([.,]\d{1,2})?" />
              <InputGroupAddon align="inline-end">€</InputGroupAddon>
            </InputGroup>
          </Field>

          <Field v-if="contactId && projects?.length" v-slot="{ id }" :label="$t('legacyDocuments.project')" :error="form.errors.case_id">
            <Select v-model="form.case_id">
              <SelectTrigger :id="id"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem :value="NO_PROJECT">{{ $t('legacyDocuments.noProject') }}</SelectItem>
                <SelectItem v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</SelectItem>
              </SelectContent>
            </Select>
          </Field>

          <Field v-slot="{ id }" :label="$t('legacyDocuments.note')" :error="form.errors.note">
            <Textarea :id="id" v-model="form.note" maxlength="2000" />
          </Field>

          <div ref="fileField">
            <Field :label="$t('legacyDocuments.file')" :error="form.errors.file">
              <div class="flex min-w-0 items-center gap-2">
                <DropArea class="min-w-0 flex-1" accept=".pdf,.jpg,.jpeg,.png" @files="pick">
                  <span class="min-w-0 truncate text-body">{{ picked ?? $t('common.drop') }}</span>
                </DropArea>
                <Button v-if="picked || form.errors.file" class="shrink-0" variant="ghost" type="button" @click="clearFile">{{ $t('common.remove') }}</Button>
              </div>
            </Field>
          </div>
        </form>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto" type="submit" form="legacy-document-form" :disabled="form.processing || !!form.errors.file" :state="form.processing ? 'loading' : 'idle'">
          {{ $t('common.save') }}
        </Button>
        <DialogClose as-child>
          <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
