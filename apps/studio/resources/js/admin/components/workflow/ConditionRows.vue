<script setup lang="ts">
import { Plus, X } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { SIMPLE_CONDITIONS, type Condition } from '@/lib/workflow/registry'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { Label } from '@/ui/label'
import FieldNumber from './FieldNumber.vue'
import FieldSelect from './FieldSelect.vue'

const props = defineProps<{
  modelValue: Condition[]
  min: number
  addLabel: string
  projectTypes: readonly string[]
}>()
const emit = defineEmits<{ 'update:modelValue': [rules: Condition[]] }>()

const { t } = useI18n()

const kinds = [...SIMPLE_CONDITIONS, 'project_type', 'contact_within_days'] as const
const options = kinds.map((value) => ({
  value,
  label: value === 'project_type' || value === 'contact_within_days' ? t(`workflowEditor.conditionForm.names.${value}`) : t(`workflowEditor.conditions.${value}.is`),
}))
const answers = [
  { value: 'yes', label: t('workflowEditor.conditionForm.yes') },
  { value: 'no', label: t('workflowEditor.conditionForm.no') },
]

const FIRST: Condition = { condition: 'customer_replied', is: true }

const change = (index: number, rule: Condition) => emit('update:modelValue', props.modelValue.map((r, i) => (i === index ? rule : r)))
const remove = (index: number) => emit('update:modelValue', props.modelValue.filter((_, i) => i !== index))

function pick(index: number, kind: string) {
  const old = props.modelValue[index]!
  const is = 'is' in old ? old.is : true
  if (kind === 'project_type') change(index, { condition: kind, values: props.projectTypes.slice(0, 1) })
  else if (kind === 'contact_within_days') change(index, { condition: kind, days: 14, is })
  else change(index, { condition: kind as (typeof SIMPLE_CONDITIONS)[number], is })
}

function toggle(index: number, rule: Extract<Condition, { condition: 'project_type' }>, type: string, on: boolean) {
  change(index, { ...rule, values: on ? [...rule.values, type] : rule.values.filter((v) => v !== type) })
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <div v-for="(rule, index) in modelValue" :key="index" class="flex flex-col gap-2 rounded-[var(--r-sm)] bg-sunk p-4">
      <div class="flex items-start gap-2">
        <FieldSelect class="min-w-0 flex-1" :model-value="rule.condition" :options="options" :aria-label="$t('workflowEditor.conditionForm.condition')" @update:model-value="(v) => pick(index, v)" />
        <Button v-if="modelValue.length > min" variant="ghost" size="icon" type="button" :aria-label="$t('common.remove')" @click="remove(index)"><X /></Button>
      </div>
      <FieldNumber
        v-if="rule.condition === 'contact_within_days'"
        :model-value="rule.days"
        :label="$t('workflowEditor.conditionForm.days')"
        :min="1"
        :max="365"
        @update:model-value="(days) => change(index, { ...rule, days } as typeof rule)"
      />
      <fieldset v-if="rule.condition === 'project_type'" class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0">
        <legend class="mb-2 text-small font-semibold">{{ $t('workflowEditor.conditionForm.projectTypes') }}</legend>
        <div v-for="type in projectTypes" :key="type" class="flex items-center gap-2">
          <Checkbox :id="`${index}-${type}`" :model-value="rule.values.includes(type)" @update:model-value="(on) => toggle(index, rule, type, on === true)" />
          <Label :for="`${index}-${type}`">{{ type }}</Label>
        </div>
      </fieldset>
      <FieldSelect
        v-else
        :model-value="rule.is ? 'yes' : 'no'"
        :options="answers"
        :aria-label="$t('workflowEditor.conditionForm.answer')"
        @update:model-value="(v) => change(index, { ...rule, is: v === 'yes' })"
      />
    </div>
    <Button class="self-start" variant="ghost" type="button" @click="emit('update:modelValue', [...modelValue, { ...FIRST }])"><Plus />{{ addLabel }}</Button>
  </div>
</template>
