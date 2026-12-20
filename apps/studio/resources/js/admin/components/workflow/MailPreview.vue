<script setup lang="ts">
import { ref, watch } from 'vue'
import { useDebounceFn } from '@vueuse/core'

const props = defineProps<{ workflowId: string; subject?: string; body: string }>()

interface Preview {
  case: { id: string; label: string }
  subject: string | null
  body: string
  missing: string[]
}

const preview = ref<Preview | null>(null)
const failed = ref(false)
let latest = 0

const load = useDebounceFn(async () => {
  const id = ++latest
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''
  try {
    const response = await fetch(`/einstellungen/workflows/${props.workflowId}/vorschau`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
      body: JSON.stringify({ subject: props.subject, body: props.body }),
    })
    if (id !== latest) return
    failed.value = !response.ok
    if (response.ok) preview.value = await response.json()
  } catch {
    if (id === latest) failed.value = true
  }
}, 300)

watch(() => [props.subject, props.body], load, { immediate: true })
</script>

<template>
  <section class="flex flex-col gap-2" aria-live="polite">
    <p v-if="failed" class="m-0 text-small text-destructive">{{ $t('workflowEditor.previewFailed') }}</p>
    <template v-if="preview">
      <p class="m-0 text-small text-muted-foreground">{{ $t('workflowEditor.sampleCase', { label: preview.case.label }) }}</p>
      <p v-if="preview.subject !== null" class="m-0 break-words text-body font-semibold">{{ preview.subject }}</p>
      <p class="m-0 whitespace-pre-wrap break-words text-body">{{ preview.body }}</p>
      <p v-if="preview.missing.length" class="m-0 text-small text-destructive">{{ $t('workflowEditor.missing', { names: preview.missing.join(', ') }) }}</p>
    </template>
  </section>
</template>
