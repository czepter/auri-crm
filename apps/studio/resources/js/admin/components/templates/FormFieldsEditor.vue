<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { Input } from '@/ui/input'
import { Field } from '@/ui/field'
import { Textarea } from '@/ui/textarea'
import { Label } from '@/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

// Shared by Create and Edit, so the two forms cannot drift into building a
// form field two different ways. optionsText is a newline-separated string
// rather than the array FormField.options actually is — a textarea can only
// bind a string; "select" reads it as its choices and "file" as its allowed
// formats. The page transforms it back on submit, the same shape
// PackageItemsEditor's page transforms euros back to cents.
export type FormFieldRow = {
  id?: string
  answered?: boolean
  label: string
  type: string
  required: boolean
  optionsText: string
  fileMaxSize?: number
  fileMultiple?: boolean
  helpText: string
  minutesPerGroup?: number
}

const { t } = useI18n()

const props = defineProps<{ fieldTypes: { value: string; label: string }[] }>()

const fields = defineModel<FormFieldRow[]>({ required: true })

// Which row is open for editing, at most one at a time — the mockup's own
// affordance (row collapsed, "Bearbeiten" opens it) has no room for two rows
// open together.
const editingIndex = ref<number | null>(null)
const dialogOpen = ref(false)
const pendingRemoval = ref<number | null>(null)
const pendingField = computed(() => (pendingRemoval.value === null ? null : fields.value[pendingRemoval.value] ?? null))

function addField(type: string) {
  // Der Index vor dem Schreiben: fields.value liest durch das Model, das die
  // neue Zeile erst nach dem Elternteil kennt — hinterher gelesen öffnete es
  // die vorige Zeile, bei der ersten gar keine.
  const added = fields.value.length

  fields.value = [...fields.value, { label: '', type, required: false, optionsText: '', fileMaxSize: 10, fileMultiple: false, helpText: '', minutesPerGroup: 2 }]
  editingIndex.value = added
}

function dropField(index: number) {
  fields.value = fields.value.filter((_, i) => i !== index)
  editingIndex.value = null
}

function removeField(index: number) {
  if (fields.value[index]?.answered) {
    pendingRemoval.value = index
    dialogOpen.value = true
    return
  }

  dropField(index)
}

function confirmRemove() {
  if (pendingRemoval.value === null) return

  dropField(pendingRemoval.value)
  pendingRemoval.value = null
  dialogOpen.value = false
}

function typeLabel(type: string): string {
  return props.fieldTypes.find((t) => t.value === type)?.label ?? type
}

// Drei Typen teilen sich das Textfeld über der einen options-Spalte, und
// jeder nennt seine Zeilen anders — siehe FormFieldType::optionRules().
function optionsLabel(type: string): string {
  return t(type === 'file' ? 'formTemplates.formatsField' : type === 'group_photos' ? 'formTemplates.shotsField' : 'formTemplates.optionsField')
}

function optionsHint(type: string): string {
  return t(type === 'file' ? 'formTemplates.formatsHint' : type === 'group_photos' ? 'formTemplates.shotsHint' : 'formTemplates.optionsHint')
}
</script>

<template>
  <div>
    <div class="flex flex-col">
      <div v-for="(field, index) in fields" :key="index" class="group/qbrow flex items-start gap-2 border-t border-rule py-2 first:border-t-0">
        <span class="mt-1 h-[22px] w-3.5 flex-none cursor-grab bg-icon-grip bg-center bg-no-repeat bg-[length:12px_18px] opacity-45 group-hover/qbrow:opacity-80"></span>

        <div v-if="editingIndex === index" class="flex-1">
          <div class="grid grid-cols-2 gap-x-6 gap-y-4">
            <Field wide>
              <Label :for="`field-label-${index}`">{{ $t('formTemplates.labelField') }}</Label>
              <Input :id="`field-label-${index}`" v-model="field.label" type="text" maxlength="255" />
            </Field>

            <Field v-if="!field.answered">
              <Label :for="`field-type-${index}`">{{ $t('formTemplates.typeField') }}</Label>
              <Select v-model="field.type">
                <SelectTrigger :id="`field-type-${index}`"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="type in fieldTypes" :key="type.value" :value="type.value">{{ type.label }}</SelectItem>
                </SelectContent>
              </Select>
            </Field>

            <div class="col-span-full flex min-w-0 flex-col gap-2">
              <Label :for="`field-help-${index}`">{{ $t('formTemplates.helpField') }}</Label>
              <Textarea :id="`field-help-${index}`" v-model="field.helpText" rows="2" maxlength="500" />
            </div>

            <div v-if="field.type === 'select' || field.type === 'file' || field.type === 'group_photos'" class="col-span-full flex min-w-0 flex-col gap-2">
              <Label :for="`field-options-${index}`">{{ optionsLabel(field.type) }}</Label>
              <Textarea :id="`field-options-${index}`" v-model="field.optionsText" rows="3" />
              <span class="text-small  text-faint">{{ optionsHint(field.type) }}</span>
            </div>

            <Field v-if="field.type === 'group_photos'">
              <Label :for="`field-minutes-${index}`">{{ $t('formTemplates.minutesField') }}</Label>
              <Input :id="`field-minutes-${index}`" v-model.number="field.minutesPerGroup" type="number" min="1" max="15" />
            </Field>

            <template v-if="field.type === 'file'">
              <Field>
                <Label :for="`field-max-size-${index}`">{{ $t('formTemplates.maxSizeField') }}</Label>
                <Input :id="`field-max-size-${index}`" v-model.number="field.fileMaxSize" type="number" min="1" :max="25" />
              </Field>

              <Field>
                <div class="flex items-center gap-2">
                  <Checkbox :id="`field-multiple-${index}`" v-model="field.fileMultiple" />
                  <Label variant="inline" :for="`field-multiple-${index}`">{{ $t('formTemplates.multipleField') }}</Label>
                </div>
              </Field>
            </template>

            <Field v-if="field.type !== 'section'">
              <div class="flex items-center gap-2">
                <Checkbox :id="`field-required-${index}`" v-model="field.required" />
                <Label variant="inline" :for="`field-required-${index}`">{{ $t('formTemplates.requiredField') }}</Label>
              </div>
            </Field>
          </div>

          <div class="mt-4 flex items-center gap-2">
            <Button variant="outline" type="button" @click="editingIndex = null">{{ $t('formTemplates.done') }}</Button>
            <Button variant="outline" tone="accent" type="button" @click="removeField(index)">{{ $t('common.remove') }}</Button>
          </div>
        </div>

        <template v-else>
          <div class="min-w-0 flex-1">
            <div class="text-small  font-semibold">{{ field.label || $t('formTemplates.untitled') }}</div>
            <div class="mt-2 flex flex-wrap items-center gap-2">
              <span class="block rounded-[5px] bg-muted px-2 py-1 text-small  font-semibold text-muted-foreground">{{ typeLabel(field.type) }}</span>
              <span v-if="field.required && field.type !== 'section'" class="block rounded-[5px] bg-muted px-2 py-1 text-small  font-semibold text-muted-foreground">{{ $t('formTemplates.requiredChip') }}</span>
              <span v-if="(field.type === 'select' || field.type === 'file' || field.type === 'group_photos') && field.optionsText" class="text-small  text-faint">{{ field.optionsText.split('\n').filter(Boolean).join(', ') }}</span>
              <span v-if="field.type === 'name_list'" class="text-small  text-faint">{{ $t('formTemplates.nameListHint') }}</span>
            </div>
            <div v-if="field.helpText" class="mt-1 truncate text-small  text-faint">{{ field.helpText }}</div>
          </div>
          <Button as="a" variant="outline" href="#" @click.prevent="editingIndex = index">{{ $t('formTemplates.edit') }}</Button>
        </template>
      </div>
    </div>

    <div class="mt-4">
      <span class="mb-2 block">{{ $t('formTemplates.questionsLabel') }}</span>
      <div class="flex flex-wrap gap-2">
        <Button
          v-for="type in fieldTypes"
          :key="type.value"
          class="px-3 py-2 text-small " as="a"
          variant="outline"
          href="#"
          @click.prevent="addField(type.value)"
        >
          {{ type.label }}
        </Button>
      </div>
    </div>

    <AlertDialog v-model:open="dialogOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {{ $t('formInstances.removeAnsweredTitle', { label: pendingField?.label || $t('formTemplates.untitled') }) }}
          </AlertDialogTitle>
          <AlertDialogDescription>
            {{ $t('formInstances.removeAnsweredBody') }}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction tone="destructive" @click="confirmRemove">{{ $t('common.remove') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </div>
</template>
