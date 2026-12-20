<script setup lang="ts">
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'

defineProps<{ modelValue: number; label?: string; ariaLabel?: string; min?: number; max?: number; error?: string }>()
defineEmits<{ 'update:modelValue': [value: number] }>()
</script>

<template>
  <Field v-slot="{ id }" :label="label" :error="error">
    <Input
      :id="id"
      type="number"
      inputmode="numeric"
      :model-value="modelValue"
      :min="min"
      :max="max"
      :aria-label="label ? undefined : ariaLabel"
      :aria-invalid="error ? true : undefined"
      :aria-describedby="error ? `${id}-error` : undefined"
      @update:model-value="(v) => $emit('update:modelValue', Number(v))"
    />
  </Field>
</template>
