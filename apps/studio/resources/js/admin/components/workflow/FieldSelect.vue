<script setup lang="ts">
import { Field } from '@/ui/field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

defineProps<{
  modelValue: string
  options: readonly { value: string; label: string }[]
  label?: string
  ariaLabel?: string
  error?: string
}>()
defineEmits<{ 'update:modelValue': [value: string] }>()
</script>

<template>
  <Field v-slot="{ id }" :label="label" :error="error">
    <Select :model-value="modelValue" @update:model-value="(v) => $emit('update:modelValue', String(v))">
      <SelectTrigger :id="id" :aria-label="label ? undefined : ariaLabel" :aria-invalid="error ? true : undefined" :aria-describedby="error ? `${id}-error` : undefined">
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        <SelectItem v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</SelectItem>
      </SelectContent>
    </Select>
  </Field>
</template>
