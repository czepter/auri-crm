<script setup lang="ts">
import { nextTick, useTemplateRef } from 'vue'
import { Plus } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Textarea } from '@/ui/textarea'
import PlaceholderText from './PlaceholderText.vue'

const props = defineProps<{
  modelValue: string
  label: string
  placeholders: readonly string[]
  multiline?: boolean
  max?: number
  error?: string
  tall?: boolean
  note?: string
}>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

const control = useTemplateRef<{ $el: HTMLInputElement | HTMLTextAreaElement }>('control')
const mirror = useTemplateRef<HTMLElement>('mirror')

function follow(event: Event) {
  const el = event.target as HTMLElement
  mirror.value?.scrollTo(el.scrollLeft, el.scrollTop)
}

function insert(name: string) {
  const el = control.value?.$el
  const token = `{${name}}`
  const from = el?.selectionStart ?? props.modelValue.length
  const to = el?.selectionEnd ?? from
  emit('update:modelValue', props.modelValue.slice(0, from) + token + props.modelValue.slice(to))
  nextTick(() => {
    el?.focus()
    el?.setSelectionRange(from + token.length, from + token.length)
  })
}

defineExpose({ insert })
</script>

<template>
  <Field v-slot="{ id }" :label="label" :error="error">
    <p v-if="note" :id="`${id}-note`" class="m-0 text-small text-muted-foreground">{{ note }}</p>
    <div class="relative rounded-[6px] bg-background">
      <div
        ref="mirror"
        aria-hidden="true"
        :class="['pointer-events-none absolute inset-0 border border-transparent px-3 py-2 font-sans text-body text-foreground', multiline ? 'overflow-auto whitespace-pre-wrap break-words' : 'overflow-hidden whitespace-pre']"
      ><PlaceholderText :text="modelValue + '\u200b'" braces /></div>
      <component
        :is="multiline ? Textarea : Input"
        :id="id"
        ref="control"
        :class="['relative bg-transparent text-transparent caret-foreground', tall && 'min-h-[480px]']"
        :model-value="modelValue"
        :aria-invalid="error ? true : undefined"
        :aria-describedby="[note && `${id}-note`, error && `${id}-error`].filter(Boolean).join(' ') || undefined"
        @update:model-value="(v: string | number) => emit('update:modelValue', String(v))"
        @scroll="follow"
      />
    </div>
    <div v-if="placeholders.length || max" class="flex items-center justify-between gap-2">
      <DropdownMenu v-if="placeholders.length">
        <DropdownMenuTrigger as-child>
          <Button variant="ghost" type="button"><Plus aria-hidden="true" />{{ $t('workflowEditor.placeholder') }}</Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent class="max-h-80 overflow-y-auto" @close-auto-focus.prevent>
          <p class="m-0 px-2 py-1 text-small font-semibold text-faint" aria-hidden="true">{{ $t('workflowEditor.insertPlaceholder') }}</p>
          <DropdownMenuItem v-for="name in placeholders" :key="name" @select="insert(name)">{{ name }}</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
      <span v-if="max" class="ml-auto text-small tabular-nums text-faint">{{ $t('workflowEditor.charCount', { n: modelValue.length, max }) }}</span>
    </div>
  </Field>
</template>
