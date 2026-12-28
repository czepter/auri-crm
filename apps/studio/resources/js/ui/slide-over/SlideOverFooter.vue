<script setup lang="ts">
import type { HTMLAttributes } from 'vue'
import { cn } from '@/lib/utils'

const props = defineProps<{ class?: HTMLAttributes['class'] }>()
</script>

<template>
  <footer
    data-slot="slide-over-footer"
    :class="cn(
      'flex items-center justify-end gap-4 border-t border-border px-8 py-4',
      'max-[640px]:flex-col max-[640px]:items-stretch max-[640px]:gap-2 max-[640px]:px-4 max-[640px]:pt-4 max-[640px]:pb-[max(var(--s4),env(safe-area-inset-bottom))]',
      props.class,
    )"
  >
    <slot />
  </footer>
</template>
