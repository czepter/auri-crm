<script setup lang="ts">
import { inject } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Field } from '@/ui/field'
import { Label } from '@/ui/label'
import { Switch } from '@/ui/switch'
import { editorKey } from './context'

defineProps<{ modelValue: boolean; label: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()

const editor = inject(editorKey)!
</script>

<template>
  <!-- An option already switched on stays switchable off without a key. -->
  <Field v-slot="{ id }" class="flex-row items-center justify-between">
    <div class="flex flex-col gap-1">
      <Label :for="id" :class="editor.ai ? '' : 'opacity-50'">{{ label }}</Label>
      <span v-if="!editor.ai" class="text-small text-faint">
        {{ $t('workflowEditor.notSetUp') }} · <Link href="/einstellungen/ki" class="text-ring">{{ $t('settings.navAi') }}</Link>
      </span>
    </div>
    <Switch :id="id" :model-value="modelValue" :disabled="!editor.ai && !modelValue" @update:model-value="(v) => emit('update:modelValue', v)" />
  </Field>
</template>
