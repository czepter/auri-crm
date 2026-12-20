<script setup lang="ts">
import { ref, watch } from 'vue'
import { useDebounceFn } from '@vueuse/core'
import PlaceholderText from './PlaceholderText.vue'

const props = defineProps<{ workflowId: string; subject?: string; body: string; local?: boolean; caseId?: string }>()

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
  if (props.local) return
  const id = ++latest
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''
  try {
    const response = await fetch(`/einstellungen/workflows/${props.workflowId}/vorschau`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
      body: JSON.stringify({ subject: props.subject, body: props.body, case: props.caseId }),
    })
    if (id !== latest) return
    failed.value = !response.ok
    if (response.ok) preview.value = await response.json()
  } catch {
    if (id === latest) failed.value = true
  }
}, 300)

watch(() => [props.subject, props.body, props.caseId], load, { immediate: true })
</script>

<template>
  <section class="flex flex-col gap-2" aria-live="polite">
    <p v-if="failed" class="m-0 text-small text-destructive">{{ $t('workflowEditor.previewFailed') }}</p>
    <template v-if="local">
      <p v-if="subject !== undefined" class="m-0 break-words text-body font-semibold"><PlaceholderText :text="subject" /></p>
      <p class="m-0 whitespace-pre-wrap break-words text-body"><PlaceholderText :text="body" /></p>
    </template>
    <template v-else-if="preview">
      <p class="m-0 text-small text-muted-foreground">{{ $t('workflowEditor.sampleCase', { label: preview.case.label }) }}</p>
      <p v-if="preview.subject !== null" class="m-0 break-words text-body font-semibold"><PlaceholderText :text="preview.subject" /></p>
      <p class="m-0 whitespace-pre-wrap break-words text-body"><PlaceholderText :text="preview.body" /></p>
      <p v-if="preview.missing.length" class="m-0 text-small text-destructive">{{ $t('workflowEditor.missing', { names: preview.missing.join(', ') }) }}</p>
    </template>
  </section>
</template>
