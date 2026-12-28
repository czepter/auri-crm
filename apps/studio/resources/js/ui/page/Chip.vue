<script setup lang="ts">
export type ChipTone = 'neutral' | 'info' | 'success' | 'warn' | 'danger'

withDefaults(defineProps<{ tone?: ChipTone }>(), { tone: 'neutral' })

const TONE: Record<ChipTone, string> = {
  neutral: 'bg-muted text-muted-foreground',
  info: 'bg-info-bg text-info',
  success: 'bg-ok-bg text-ok',
  warn: 'bg-due-bg text-due',
  danger: 'bg-late-bg text-destructive',
}
</script>

<template>
  <span :class="['inline-flex flex-none items-center gap-2 whitespace-nowrap rounded-[var(--r-pill)] px-2 py-1 text-small font-semibold', TONE[tone]]"><slot /></span>
</template>
