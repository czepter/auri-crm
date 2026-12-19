<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { Button } from '@/ui/button'

defineProps<{ count: number }>()
const emit = defineEmits<{ confirm: []; cancel: [] }>()

const confirm = ref<{ $el: HTMLElement } | null>(null)

function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('cancel')
}

onMounted(() => {
  window.addEventListener('keydown', onKey)
  confirm.value?.$el.focus()
})
onUnmounted(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <div
    data-tokens
    role="dialog"
    aria-modal="true"
    aria-labelledby="private-sheet-title"
    class="fixed inset-0 z-60 flex items-end justify-center bg-[rgba(12,10,9,.7)] min-[761px]:items-center"
    @click.self="emit('cancel')"
  >
    <div class="w-full rounded-t-xl bg-background px-6 pt-6 pb-[calc(24px+env(safe-area-inset-bottom))] min-[761px]:max-w-[400px] min-[761px]:rounded-xl min-[761px]:pb-6">
      <h2 id="private-sheet-title" class="m-0 mb-4 text-body font-semibold text-foreground">{{ $t('gallery.privateSheetTitle', count) }}</h2>
      <p class="m-0 mb-6 text-body text-muted-foreground">{{ $t('gallery.privateSheetBody') }}</p>

      <div class="flex flex-col gap-2">
        <Button ref="confirm" class="min-h-11 w-full justify-center" type="button" @click="emit('confirm')">{{ $t('gallery.privateSheetConfirm', count) }}</Button>
        <Button class="min-h-11 w-full justify-center" type="button" variant="portal-ghost" @click="emit('cancel')">{{ $t('common.cancel') }}</Button>
      </div>
    </div>
  </div>
</template>
